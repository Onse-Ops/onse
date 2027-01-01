<?php

namespace App\Commitments;

use App\Enums\InvoiceKind;
use App\Enums\InvoiceStatus;
use App\Enums\JournalStatus;
use App\Enums\MoneyAccountType;
use App\Enums\Permission;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\Money;
use App\Ledger\Reports\Balances;
use App\Models\ExpectedPayment;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\Settings;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The payments calendar: what is past its date and unanswered, the coming
 * days with money in and out, and whether each account can cover the week.
 * A viewer sees the companies whose finances they read plus the commitments
 * they look after; account balances only for the former.
 */
final class PaymentCalendar
{
    public const DAYS = 30;

    /** The funding check looks this far. */
    public const FUNDING_DAYS = 7;

    public function __construct(private readonly ExchangeRates $rates, private readonly Balances $balances, private readonly PaymentMatcher $matcher) {}

    /** Someone with neither finance access nor a commitment to look after has no calendar. */
    public static function canOpen(User $user): bool
    {
        return $user->access()->canAnywhere(Permission::FinanceView)
            || $user->is_active && ExpectedPayment::query()->whereHas('commitment.responsibles', fn (Builder $q) => $q->whereKey($user->id))->exists();
    }

    /** Past their date and still open, for someone who sees and can answer them (the Inbox badge). */
    public static function waitingCount(User $user): int
    {
        $post = $user->access()->entityIdsWith(Permission::FinancePost);
        $view = $user->access()->entityIdsWith(Permission::FinanceView);
        $entityIds = $post === null ? $view : ($view === null ? $post : array_values(array_intersect($post, $view)));

        return ExpectedPayment::query()->where('status', ExpectedPayment::OPEN)->whereDate('due_on', '<', CarbonImmutable::today()->toDateString())
            ->when($entityIds !== null, fn (Builder $q) => $q->whereHas('commitment', fn (Builder $c) => $c->whereIn('entity_id', $entityIds)
                ->orWhereHas('responsibles', fn (Builder $r) => $r->whereKey($user->id))))
            ->count();
    }

    /**
     * @param  int  $fundingDays  how far "can the accounts cover it" looks
     * @return array<string, mixed>
     */
    public function build(User $user, ?int $entityId = null, int $fundingDays = self::FUNDING_DAYS): array
    {
        $today = CarbonImmutable::today();
        $until = $today->addDays(self::DAYS);
        $payments = $this->payments($user, $entityId, $today, $until);
        $data = AccountData::until($payments->map(fn (ExpectedPayment $p) => $p->commitment->money_account_id)->unique()->values()->all());
        $currency = Settings::reportingCurrency();
        $missing = [];

        // Statement lines are for those who may book them.
        $suggestions = $this->matcher->suggestions($payments->filter(fn (ExpectedPayment $p) => $p->status === ExpectedPayment::OPEN
            && $p->due_on->lessThanOrEqualTo($today->addDays(PaymentMatcher::DAYS_BEFORE)) && $user->can(Permission::FinancePost->value, $p->commitment->entity_id)));

        $rows = $payments->map(function (ExpectedPayment $p) use ($user, $data, $today, $suggestions) {
            $c = $p->commitment;
            $dataUntil = $data[$c->money_account_id] ?? null;
            $state = PaymentState::of($p, $c, $dataUntil, $today);
            [$amount, $currencyCode, $exact] = self::owed($user, $p);

            return [
                'key' => "payment-{$p->id}",
                'id' => $p->id,
                'commitmentId' => $c->id,
                'name' => $c->description,
                'type' => $c->type,
                'entity' => $c->entity->code,
                'counterparty' => $c->counterparty?->name,
                'dueOn' => $p->due_on->toDateString(),
                'blockedOn' => $c->type === 'expense' ? $p->due_on->addDays($c->grace_days)->toDateString() : null,
                'amount' => Money::str($amount),
                'currency' => $currencyCode,
                'varies' => $c->amount_min !== null && ! $exact,
                'method' => $c->payment_method?->label(),
                'methodKey' => $c->payment_method?->value,
                'entityId' => $c->entity_id,
                'accountId' => $c->money_account_id,
                'accountName' => $c->moneyAccount->name,
                'mine' => $c->responsibles->contains('id', $user->id),
                // Nobody active looks after it: finance has to.
                'unattended' => ! $c->responsibles->contains(fn (User $u) => $u->is_active),
                'paidWith' => $c->card?->name() ?? $c->moneyAccount->name,
                'cardExpired' => $c->card !== null && $c->card->expires_on->lessThan($p->due_on),
                'dataUntil' => $dataUntil?->toDateString(),
                'state' => $state->value,
                'stateLabel' => $state->label(),
                'attention' => $state->needsAttention(),
                'paidOn' => $p->paid_on?->toDateString(),
                'note' => $p->note,
                'resolvedBy' => $p->resolver?->name,
                'responsibles' => $c->responsibles->pluck('name')->all(),
                'canResolve' => $user->can(Permission::FinancePost->value, $c->entity_id) || $c->responsibles->contains('id', $user->id),
                // Found in the bank or wallet data, not only said by a person.
                'seen' => PaymentLine::keyOf($p) !== null,
                'invoice' => $p->invoice !== null && $user->can(Permission::FinanceView->value, $c->entity_id)
                    ? ['number' => $p->invoice->number, 'url' => Modules::on(Module::Invoicing) ? route('finance.invoices.show', $p->invoice) : null] : null,
                'entryUrl' => $p->journal_entry_id !== null && $user->can(Permission::FinanceView->value, $c->entity_id) ? route('finance.transactions.show', $p->journal_entry_id) : null,
                'suggestions' => array_map(fn (PaymentLine $l) => [
                    'kind' => $l->kind, 'id' => $l->id, 'date' => $l->date->toDateString(), 'amount' => Money::str($l->amount), 'currency' => $l->currency, 'text' => $l->text,
                ], $suggestions[$p->id] ?? []),
                'canRecord' => ! isset($suggestions[$p->id]) && ExpectedPayments::canRecord($user, $p, $c),
                'recordAmount' => $p->currency_code === $c->moneyAccount->currency_code ? Money::str(Money::of($p->amount)) : null,
                'accountCurrency' => $c->moneyAccount->currency_code,
            ];
        });

        $invoices = $this->invoices($user, $entityId, $until);
        $rows = $rows->concat($invoices->map(fn (Invoice $i) => $this->invoiceRow($i, $today)))
            ->sortBy(fn (array $r) => [$r['dueOn'], $r['key']])->values();

        // What the coming days bring and cost; answered ones no longer count.
        $sums = ['expense' => BigDecimal::zero(), 'income' => BigDecimal::zero()];
        foreach ($payments as $p) {
            if ($p->status !== ExpectedPayment::OPEN || $p->due_on->lessThan($today)) {
                continue;
            }
            [$amount, $currencyCode] = self::owed($user, $p);
            $value = $this->convert($amount, $currencyCode, $currency, $today);
            if ($value === null) {
                $missing[$currencyCode] = true;

                continue;
            }
            $side = $p->commitment->type === 'income' ? 'income' : 'expense';
            $sums[$side] = $sums[$side]->plus($value);
        }

        foreach ($invoices as $i) {
            if (CarbonImmutable::parse($i->due_date)->lessThan($today)) {
                continue;
            }
            $value = $this->convert(BigDecimal::of($i->due()), $i->currency_code, $currency, $today);
            if ($value === null) {
                $missing[$i->currency_code] = true;

                continue;
            }
            $side = $i->kind === InvoiceKind::Sales ? 'income' : 'expense';
            $sums[$side] = $sums[$side]->plus($value);
        }

        return [
            'today' => $today->toDateString(),
            'until' => $until->toDateString(),
            // Worst first, then the oldest.
            'attention' => $rows->filter(fn (array $r) => $r['attention'])
                ->sortBy(fn (array $r) => [array_search($r['state'], ['at_risk', 'overdue', 'unconfirmed'], true), $r['dueOn']])->values()->all(),
            'upcoming' => $rows->filter(fn (array $r) => $r['dueOn'] >= $today->toDateString())->values()->all(),
            'answered' => $rows->filter(fn (array $r) => ! $r['attention'] && $r['dueOn'] < $today->toDateString())->sortByDesc('dueOn')->values()->all(),
            'totals' => [
                'currency' => $currency,
                'expense' => Money::str(Money::round($sums['expense'], $currency)),
                'income' => Money::str(Money::round($sums['income'], $currency)),
                'missingRates' => array_keys($missing),
            ],
            'accounts' => $this->funding($user, $payments, $data, $today, $fundingDays),
        ];
    }

    /**
     * What is still to be paid: the usual amount, or what its open bill says
     * (for those who may see the bill).
     *
     * @return array{BigDecimal, string, bool} amount, currency, whether it is exact
     */
    public static function owed(User $user, ExpectedPayment $p): array
    {
        $invoice = $p->openInvoice();

        return $invoice !== null && $user->can(Permission::FinanceView->value, $p->commitment->entity_id)
            ? [BigDecimal::of($invoice->due()), $invoice->currency_code, true]
            : [Money::of($p->amount), $p->currency_code, false];
    }

    /**
     * Open bills and invoices that no expected payment stands for.
     *
     * @return Collection<int, Invoice>
     */
    private function invoices(User $user, ?int $entityId, CarbonImmutable $until): Collection
    {
        if (! Modules::on(Module::Invoicing) || ! $user->access()->canAnywhere(Permission::FinanceView)) {
            return collect();
        }
        $entityIds = $user->access()->entityIdsWith(Permission::FinanceView);

        return Invoice::query()->with(['entity:id,code', 'counterparty:id,name'])
            ->where('status', InvoiceStatus::Issued)->where('type', 'invoice')->whereNotNull('counterparty_id')
            ->whereNotNull('due_date')->whereDate('due_date', '<=', $until->toDateString())
            ->when($entityIds !== null, fn (Builder $q) => $q->whereIn('entity_id', $entityIds))
            ->when($entityId !== null, fn (Builder $q) => $q->where('entity_id', $entityId))
            ->whereNotExists(fn ($q) => $q->from('expected_payments')->whereColumn('expected_payments.invoice_id', 'invoices.id')
                // Skipped: the bill itself is still to be paid.
                ->where('expected_payments.status', '!=', ExpectedPayment::SKIPPED))
            ->orderBy('due_date')->orderBy('id')->get()->toBase();
    }

    /**
     * An invoice as a calendar row: the books say whether it is paid, so it
     * is answered there and is never a guess.
     *
     * @return array<string, mixed>
     */
    private function invoiceRow(Invoice $i, CarbonImmutable $today): array
    {
        $due = CarbonImmutable::parse($i->due_date);
        $state = $due->greaterThan($today) ? PaymentState::Upcoming : ($due->isSameDay($today) ? PaymentState::Due : PaymentState::Overdue);

        return [
            'key' => "invoice-{$i->id}",
            'id' => null,
            'name' => $i->partnerName(),
            'type' => $i->kind === InvoiceKind::Sales ? 'income' : 'expense',
            'entity' => $i->entity->code,
            'counterparty' => null,
            'dueOn' => $due->toDateString(),
            'blockedOn' => null,
            'amount' => $i->due(),
            'currency' => $i->currency_code,
            'varies' => false,
            'methodKey' => null,
            'entityId' => $i->entity_id,
            'accountId' => null,
            'accountName' => null,
            'mine' => false,
            'unattended' => false,
            'method' => $i->kind === InvoiceKind::Sales ? __('Sales invoice') : __('Purchase bill'),
            'paidWith' => $i->number,
            'cardExpired' => false,
            'dataUntil' => null,
            'state' => $state->value,
            'stateLabel' => $state->label(),
            'attention' => $state->needsAttention(),
            'paidOn' => null,
            'note' => null,
            'resolvedBy' => null,
            'responsibles' => [],
            'canResolve' => false,
            'seen' => false,
            'invoice' => ['number' => $i->number, 'url' => route('finance.invoices.show', $i)],
            'entryUrl' => null,
            'suggestions' => [],
            'canRecord' => false,
            'recordAmount' => null,
            'accountCurrency' => null,
        ];
    }

    /** @return Collection<int, ExpectedPayment> */
    private function payments(User $user, ?int $entityId, CarbonImmutable $today, CarbonImmutable $until): Collection
    {
        $entityIds = $user->access()->entityIdsWith(Permission::FinanceView);

        return ExpectedPayment::query()
            ->with(['commitment' => fn ($q) => $q->with(['entity:id,code', 'counterparty:id,name', 'card', 'moneyAccount', 'responsibles:id,name,is_active', 'lastEntry.reversedBy']), 'resolver:id,name', 'invoice', 'journalEntry.reversedBy'])
            ->whereDate('due_on', '<=', $until->toDateString())
            // Unanswered ones however old; answered ones for a month after the
            // answer, so a wrong one can still be undone.
            ->where(fn (Builder $q) => $q->where('status', ExpectedPayment::OPEN)
                ->orWhereDate('due_on', '>=', $today->toDateString())
                ->orWhere('resolved_at', '>=', $today->subDays(self::DAYS)))
            ->whereHas('commitment', fn (Builder $q) => $q
                ->when($entityId !== null, fn (Builder $w) => $w->where('entity_id', $entityId))
                ->when($entityIds !== null, fn (Builder $w) => $w->where(fn (Builder $or) => $or
                    ->whereIn('entity_id', $entityIds)
                    ->orWhereHas('responsibles', fn (Builder $r) => $r->whereKey($user->id)))))
            ->orderBy('due_on')->orderBy('id')->get()->toBase();
    }

    /**
     * Per account: what must leave it within the week (unanswered payments
     * included) against its balance in the books. One whose own draft was
     * posted has left the balance already. Money expected in is not counted on.
     *
     * @param  Collection<int, ExpectedPayment>  $payments
     * @param  array<int, CarbonImmutable>  $data
     * @return list<array<string, mixed>>
     */
    private function funding(User $user, Collection $payments, array $data, CarbonImmutable $today, int $days): array
    {
        $week = $today->addDays($days);
        $booked = JournalEntry::query()->where('status', JournalStatus::Posted)->whereDoesntHave('reversedBy')
            ->whereIn('id', $payments->map(fn (ExpectedPayment $p) => $p->commitment->last_entry_id)->filter()->unique()->values())
            ->get(['id', 'date'])->mapWithKeys(fn (JournalEntry $e) => [$e->id => $e->date->toDateString()]);
        $due = $payments->filter(fn (ExpectedPayment $p) => $p->status === ExpectedPayment::OPEN && $p->commitment->type === 'expense'
            && $p->due_on->lessThanOrEqualTo($week) && $user->can(Permission::FinanceView->value, $p->commitment->entity_id)
            && $booked->get($p->commitment->last_entry_id) !== $p->due_on->toDateString())
            ->groupBy(fn (ExpectedPayment $p) => $p->commitment->money_account_id);
        /** @var Collection<int, MoneyAccount> $accounts */
        $accounts = MoneyAccount::query()->with('entity:id,code')->whereIn('id', $due->keys())->orderBy('name')->get();
        $balances = $this->balances->forAccounts($accounts, $today, Settings::reportingCurrency());

        $out = [];
        foreach ($accounts as $m) {
            // A person's pocket has no balance to run out of.
            if ($m->type->isLiability()) {
                continue;
            }
            $needed = BigDecimal::zero();
            $complete = true;
            foreach ($due->get($m->id, collect()) as $p) {
                [$amount, $currencyCode] = self::owed($user, $p);
                $value = $this->convert($amount, $currencyCode, $m->currency_code, $today);
                $complete = $complete && $value !== null;
                $needed = $needed->plus($value ?? BigDecimal::zero());
            }
            $balance = BigDecimal::of($balances[$m->id]['native']);
            // A card at or below zero runs on credit: what is left of it isn't known.
            if ($m->type === MoneyAccountType::Card && ! $balance->isPositive()) {
                continue;
            }
            $out[] = [
                'id' => $m->id,
                'entityId' => $m->entity_id,
                'name' => $m->name,
                'entity' => $m->entity->code,
                'currency' => $m->currency_code,
                'needed' => Money::str(Money::round($needed, $m->currency_code)),
                'complete' => $complete,
                'balance' => Money::str($balance),
                'short' => $needed->isGreaterThan($balance) ? Money::str(Money::round($needed->minus($balance), $m->currency_code)) : null,
                'dataUntil' => isset($data[$m->id]) ? $data[$m->id]->toDateString() : null,
            ];
        }
        usort($out, fn (array $a, array $b) => ($a['short'] === null) <=> ($b['short'] === null));

        return $out;
    }

    private function convert(BigDecimal $amount, string $from, string $to, CarbonImmutable $day): ?BigDecimal
    {
        try {
            return $this->rates->convert($amount, $from, $to, $day);
        } catch (MissingRateException) {
            return null;
        }
    }
}
