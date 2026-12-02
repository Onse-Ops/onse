<?php

namespace App\Crypto;

use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\WalletToken;
use App\Models\WalletTransaction;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/**
 * Pending wallet transfers that a draft already books — e.g. a card top-up
 * entered from a statement, whose USDT side is the transfer the wallet saw.
 * A match moves the same amount through the same wallet, in the same
 * direction, within a few days; each transfer goes to at most one draft
 * (the closest in date). Posting the draft can then link it ("link").
 */
final class WalletMatches
{
    public const DAYS = 3;

    /**
     * @param  Collection<int, JournalEntry>  $entries  drafts with `lines` loaded
     * @return array<int, WalletTransaction> keyed by entry id
     */
    public function forDrafts(Collection $entries): array
    {
        $entries = $entries->reject(fn (JournalEntry $e) => in_array($e->meta['source'] ?? null, ['wallet', 'payroll'], true));
        if ($entries->isEmpty()) {
            return [];
        }

        $glIds = $entries->flatMap(fn (JournalEntry $e) => $e->lines->pluck('gl_account_id'))->unique()->values()->all();
        /** @var Collection<int, Collection<int, WalletToken>> $tokensByGl */
        $tokensByGl = WalletToken::query()->with('moneyAccount:id,gl_account_id')
            ->whereHas('moneyAccount', fn ($q) => $q->whereIn('gl_account_id', $glIds))
            ->get()->groupBy(fn (WalletToken $t) => $t->moneyAccount->gl_account_id);
        if ($tokensByGl->isEmpty()) {
            return [];
        }

        $from = $entries->min(fn (JournalEntry $e) => $e->date)->copy()->subDays(self::DAYS + 1);
        $to = $entries->max(fn (JournalEntry $e) => $e->date)->copy()->addDays(self::DAYS + 2);
        $pending = WalletTransaction::query()->pending()
            ->whereIn('wallet_token_id', $tokensByGl->flatten()->pluck('id'))
            ->whereBetween('occurred_at', [$from, $to])
            ->where('direction', '!=', 'self')
            ->with('wallet:id,entity_id,label,chain')
            ->get();
        if ($pending->isEmpty()) {
            return [];
        }

        // Every (entry, transfer) pair that fits, closest dates first.
        $pairs = [];
        foreach ($entries as $entry) {
            foreach ($entry->lines->groupBy('gl_account_id') as $glId => $lines) {
                $tokens = $tokensByGl->get($glId);
                if ($tokens === null) {
                    continue;
                }
                $net = $lines->reduce(fn (BigDecimal $c, JournalLine $l) => BigDecimal::of($l->debit)->isPositive() ? $c->plus(BigDecimal::of($l->amount)) : $c->minus(BigDecimal::of($l->amount)), BigDecimal::zero());
                if ($net->isZero()) {
                    continue;
                }
                $direction = $net->isPositive() ? 'in' : 'out';
                $size = $net->abs();

                foreach ($pending as $tx) {
                    if (! $tokens->contains('id', $tx->wallet_token_id) || $tx->direction !== $direction || $tx->wallet->entity_id !== $entry->entity_id) {
                        continue;
                    }
                    $amount = BigDecimal::of($tx->amount);
                    $withFee = $direction === 'out' && $tx->fee_amount !== null && $tx->fee_currency === $tx->currency_code
                        ? $amount->plus(BigDecimal::of((string) $tx->fee_amount))
                        : $amount;
                    if (! $amount->isEqualTo($size) && ! $withFee->isEqualTo($size)) {
                        continue;
                    }
                    $day = $tx->occurred_at->setTimezone(config('app.timezone'))->startOfDay();
                    $gap = (int) abs($day->diffInDays($entry->date->copy()->startOfDay()));
                    if ($gap > self::DAYS) {
                        continue;
                    }
                    $pairs[] = [$gap, $entry->id, $tx];
                }
            }
        }

        usort($pairs, fn (array $a, array $b) => [$a[0], $a[1], $a[2]->id] <=> [$b[0], $b[1], $b[2]->id]);

        $matches = [];
        $used = [];
        foreach ($pairs as [, $entryId, $tx]) {
            if (isset($matches[$entryId]) || isset($used[$tx->id])) {
                continue;
            }
            $matches[$entryId] = $tx;
            $used[$tx->id] = true;
        }

        return $matches;
    }
}
