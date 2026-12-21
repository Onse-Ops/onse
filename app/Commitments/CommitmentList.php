<?php

namespace App\Commitments;

use App\Enums\Permission;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\Money;
use App\Models\Commitment;
use App\Models\User;
use App\Support\Settings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Commitments of the companies where the viewer reads finances, as rows for
 * the list and the counterparty page, and what the active ones come to per
 * month in the reporting currency.
 */
final class CommitmentList
{
    public function __construct(private readonly ExchangeRates $rates) {}

    /**
     * @return array{rows: list<array<string, mixed>>, monthly: array{currency: string, expense: string, income: string, missingRates: list<string>}}
     */
    public function build(User $user, ?int $entityId = null, ?int $counterpartyId = null): array
    {
        $entityIds = $user->access()->entityIdsWith(Permission::FinanceView);
        $commitments = Commitment::query()
            ->with(['entity:id,code,name', 'moneyAccount:id,name,currency_code', 'category:id,code,name', 'counterparty:id,name', 'card', 'responsibles:id,name'])
            ->when($entityIds !== null, fn (Builder $q) => $q->whereIn('entity_id', $entityIds))
            ->when($entityId !== null, fn (Builder $q) => $q->where('entity_id', $entityId))
            ->when($counterpartyId !== null, fn (Builder $q) => $q->where('counterparty_id', $counterpartyId))
            ->orderByDesc('is_active')->orderBy('next_date')->orderBy('id')->get();

        $today = CarbonImmutable::today();

        return [
            'rows' => array_values($commitments->map(fn (Commitment $c) => [
                'id' => $c->id,
                'type' => $c->type,
                'name' => $c->description,
                'entity' => $c->entity->code,
                'counterparty' => $c->counterparty !== null ? ['id' => $c->counterparty->id, 'name' => $c->counterparty->name] : null,
                'category' => trim($c->category->code.' '.$c->category->name),
                'amount' => Money::str(Money::of($c->amount)),
                'amountMin' => $c->amount_min !== null ? Money::str(Money::of($c->amount_min)) : null,
                'amountMax' => $c->amount_max !== null ? Money::str(Money::of($c->amount_max)) : null,
                'currency' => $c->currency(),
                'everyMonths' => $c->every_months,
                'nextDate' => $c->next_date->toDateString(),
                'method' => $c->payment_method?->label(),
                'account' => $c->moneyAccount->name,
                'card' => $c->card !== null ? ['name' => $c->card->name(), 'expiresBeforeNext' => $c->card->expires_on->lessThan($c->next_date)] : null,
                'graceDays' => $c->grace_days,
                'responsibles' => $c->responsibles->pluck('name')->all(),
                'renewsOn' => $c->renews_on?->toDateString(),
                'cancelBy' => $c->cancelBy()?->toDateString(),
                'renewalPassed' => $c->renews_on !== null && $c->renews_on->lessThan($today),
                'isActive' => $c->is_active,
                'finished' => ! $c->is_active && Schedule::isPastEnd($c),
                'createsDrafts' => $c->creates_drafts,
                'lastEntryId' => $c->last_entry_id,
                'canManage' => $user->can(Permission::FinancePost->value, $c->entity_id),
            ])->all()),
            'monthly' => $this->monthly($commitments->filter(fn (Commitment $c) => $c->is_active)->all(), $today),
        ];
    }

    /**
     * @param  array<Commitment>  $commitments
     * @return array{currency: string, expense: string, income: string, missingRates: list<string>}
     */
    private function monthly(array $commitments, CarbonImmutable $today): array
    {
        $currency = Settings::reportingCurrency();
        $sums = ['expense' => BigDecimal::zero(), 'income' => BigDecimal::zero()];
        $missing = [];
        foreach ($commitments as $c) {
            $perMonth = Money::of($c->amount)->dividedBy(max(1, $c->every_months), Money::SCALE, RoundingMode::HalfUp);
            try {
                $value = $perMonth->multipliedBy($this->rates->rate($c->currency(), $currency, $today));
            } catch (MissingRateException) {
                $missing[$c->currency()] = true;

                continue;
            }
            $side = $c->type === 'income' ? 'income' : 'expense';
            $sums[$side] = $sums[$side]->plus($value);
        }

        return [
            'currency' => $currency,
            'expense' => Money::str(Money::round($sums['expense'], $currency)),
            'income' => Money::str(Money::round($sums['income'], $currency)),
            'missingRates' => array_keys($missing),
        ];
    }
}
