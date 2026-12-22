<?php

namespace App\Commitments;

use App\Audit\Audit;
use App\Counterparties\CounterpartyDocumentAccess;
use App\Enums\AccountType;
use App\Enums\PaymentMethod;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Ledger\Operations\OperationSupport;
use App\Models\Commitment;
use App\Models\CounterpartyDocument;
use App\Models\Entity;
use App\Models\PaymentCard;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of commitments. The caller has checked finance.post in
 * the entity; everything a commitment points at is checked against it here.
 */
final class Commitments
{
    public function __construct(private readonly OperationSupport $support, private readonly ExpectedPayments $expected) {}

    /**
     * @param  array<string, mixed>  $data  validated input
     */
    public function save(User $user, Entity $entity, array $data, ?Commitment $commitment = null): Commitment
    {
        return DB::transaction(function () use ($user, $entity, $data, $commitment) {
            // Locked: the daily run moves the same dates.
            $c = $commitment === null ? new Commitment : Commitment::query()->whereKey($commitment->id)->lockForUpdate()->firstOrFail();
            if ($c->exists && $c->entity_id !== $entity->id) {
                throw new LedgerException(__('A commitment stays in its entity.'), 'entity_id');
            }
            $responsibles = $data['responsible_ids'];
            $this->checkResponsibles($c, $responsibles);

            $wasActive = $c->is_active;
            $stoodAt = $c->exists ? $c->next_date : null;
            $c->fill($this->attributes($user, $entity, $data, $c));
            $c->entity_id = $entity->id;
            $this->reschedule($c, $wasActive);
            // Drafts are recorded in the author's name: whoever saves it takes over from one who left.
            if (! $c->exists || ($c->creates_drafts && ! $c->authorCanPost())) {
                $c->created_by = $user->id;
            }
            $c->updated_by = $user->id;
            $c->save();
            $this->syncResponsibles($user, $c, $responsibles);
            $this->expected->plan($c->load('moneyAccount'), $stoodAt);
            PaymentMatcher::runAfterCommit([$c->money_account_id]);

            return $c;
        });
    }

    /**
     * The model logs its own fields only, so a change of people is logged here.
     *
     * @param  list<int>  $ids
     */
    private function syncResponsibles(User $user, Commitment $c, array $ids): void
    {
        $names = fn () => $c->responsibles()->orderBy('name')->pluck('name')->all();
        $before = $names();
        $changes = $c->responsibles()->sync($ids);
        if (! $c->wasRecentlyCreated && ($changes['attached'] !== [] || $changes['detached'] !== [])) {
            Audit::log('responsibles_changed', $c, ['old' => $before, 'new' => $names()], $user, 'finance');
        }
    }

    private function reschedule(Commitment $c, ?bool $wasActive): void
    {
        if (! $c->exists || $c->isDirty('next_date')) {
            // A date the user chose is the new anchor.
            $c->anchor_date = $c->next_date;
            $c->occurrences = 0;
        } else {
            if ($c->isDirty('every_months')) {
                Schedule::reanchor($c);
            }
            if (! $wasActive && $c->is_active) {
                // Resuming: nothing for the paused months, continue from today.
                Schedule::skipTo($c, CarbonImmutable::today());
            }
        }
        Schedule::finishIfPastEnd($c);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(User $user, Entity $entity, array $data, Commitment $c): array
    {
        $account = $this->support->moneyAccount($data['money_account_id'], $entity, 'money_account_id');
        $this->support->category($data['category_id'], $entity, $data['type'] === 'income' ? AccountType::Revenue : AccountType::Expense);
        $currency = $data['currency_code'] ?? $account->currency_code;
        $amount = $this->support->positiveAmount($data['amount'], 'amount', $currency);
        [$min, $max] = $this->range($data, $amount, $currency);

        $drafts = (bool) ($data['creates_drafts'] ?? false);
        if ($drafts && $currency !== $account->currency_code) {
            throw new LedgerException(__('Drafts need an amount in the account’s currency (:currency).', ['currency' => $account->currency_code]), 'creates_drafts');
        }

        $renews = $data['renews_on'] ?? null;

        return [
            ...collect($data)->only(['type', 'money_account_id', 'category_id', 'counterparty_id', 'description', 'every_months', 'next_date', 'end_date', 'is_active', 'payment_method', 'notes'])->all(),
            'amount' => Money::str($amount), 'amount_min' => $min, 'amount_max' => $max, 'currency_code' => $currency,
            'payment_card_id' => $this->card($entity, $data, $c),
            'grace_days' => $data['grace_days'] ?? 3,
            'counterparty_document_id' => $this->contract($user, $entity, $data, $c),
            'renews_on' => $renews,
            // Both only mean something with a renewal date.
            'notice_days' => $renews !== null ? ($data['notice_days'] ?? null) : null,
            'auto_renew' => $renews !== null && (bool) ($data['auto_renew'] ?? false),
            'creates_drafts' => $drafts,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{string|null, string|null}
     */
    private function range(array $data, BigDecimal $amount, string $currency): array
    {
        if (blank($data['amount_min'] ?? null) && blank($data['amount_max'] ?? null)) {
            return [null, null];
        }
        if (blank($data['amount_min'] ?? null) || blank($data['amount_max'] ?? null)) {
            throw new LedgerException(__('Give both ends of the range, or neither.'), blank($data['amount_min'] ?? null) ? 'amount_min' : 'amount_max');
        }
        $min = $this->support->positiveAmount($data['amount_min'], 'amount_min', $currency);
        $max = $this->support->positiveAmount($data['amount_max'], 'amount_max', $currency);
        if ($min->isGreaterThan($amount)) {
            throw new LedgerException(__('The usual amount must be within the range.'), 'amount_min');
        }
        if ($max->isLessThan($amount)) {
            throw new LedgerException(__('The usual amount must be within the range.'), 'amount_max');
        }

        return [Money::str($min), Money::str($max)];
    }

    /** @param  array<string, mixed>  $data */
    private function card(Entity $entity, array $data, Commitment $c): ?int
    {
        if ($data['payment_method'] !== PaymentMethod::Card->value || blank($data['payment_card_id'] ?? null)) {
            return null;
        }
        // Locked, so it can't be deleted or archived under us.
        $card = PaymentCard::query()->whereKey((int) $data['payment_card_id'])->where('entity_id', $entity->id)->lockForUpdate()->first();
        if ($card === null) {
            throw new LedgerException(__('Choose a card of :entity.', ['entity' => $entity->code]), 'payment_card_id');
        }
        if ($card->archived_at !== null && $card->id !== $c->payment_card_id) {
            throw new LedgerException(__('This card is archived.'), 'payment_card_id');
        }

        return $card->id;
    }

    /** @param  array<string, mixed>  $data */
    private function contract(User $user, Entity $entity, array $data, Commitment $c): ?int
    {
        if (blank($data['counterparty_document_id'] ?? null)) {
            return null;
        }
        $document = CounterpartyDocument::query()->whereKey((int) $data['counterparty_document_id'])
            ->where('entity_id', $entity->id)->where('counterparty_id', $data['counterparty_id'] ?? null)->first();
        if ($document === null || ($document->id !== $c->counterparty_document_id && ! CounterpartyDocumentAccess::canView($user, $document))) {
            throw new LedgerException(__('Choose a document between this company and the counterparty.'), 'counterparty_document_id');
        }

        return $document->id;
    }

    /**
     * Active people only; someone since deactivated may stay on it.
     *
     * @param  list<int>  $ids
     */
    private function checkResponsibles(Commitment $c, array $ids): void
    {
        $allowed = User::query()->humans()->where('is_active', true)->whereIn('id', $ids)->pluck('id')
            ->merge($c->exists ? $c->responsibles()->pluck('users.id') : []);
        if (array_diff($ids, $allowed->all()) !== []) {
            throw new LedgerException(__('Choose active users.'), 'responsible_ids');
        }
    }
}
