<?php

namespace App\Banking;

use App\Enums\AccountType;
use App\Enums\JournalType;
use App\Models\BankImportRow;
use App\Models\BankRule;
use App\Models\Counterparty;
use App\Models\GlAccount;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/**
 * Which category a waiting statement line probably belongs to: the one most
 * lines of the same payee were booked to in the same books. Counted, not
 * guessed, and shown with the numbers. A rule someone made for the line goes
 * first. Nothing is booked by it: a person picks it.
 */
final class CategorySuggestions
{
    /** Newest booked lines per company that are looked at. */
    private const HISTORY = 3000;

    /** A payee's latest lines that count, so a changed habit wins after a while. */
    private const LATEST = 20;

    /**
     * @param  Collection<int, BankImportRow>  $rows  with moneyAccount loaded
     * @param  array<int, mixed>  $payments  lines known to pay something (InboxPayment::forLines): those need no guess
     * @return array<int, array{categoryId: int, category: string, counterpartyId: int|null, counterparty: string|null, count: int, of: int, refund: bool, rule: string|null, ruleAuto: bool}> by line id; rule = the words of the rule it comes from
     */
    public function for(Collection $rows, array $payments = []): array
    {
        $waiting = $rows->filter(fn (BankImportRow $r) => in_array($r->status, ['pending', 'duplicate'], true) && ! isset($payments[$r->id]));
        $rules = $waiting->isEmpty() ? collect() : BankRule::query()->whereIn('entity_id', $waiting->map(fn (BankImportRow $r) => $r->moneyAccount->entity_id)->unique())->get()->groupBy('entity_id');
        $found = [];
        foreach ($waiting->groupBy(fn (BankImportRow $r) => $r->moneyAccount->entity_id) as $entityId => $ours) {
            $history = $this->history((int) $entityId, $ours->map(fn (BankImportRow $r) => self::payee($r))->filter()->unique()->flip()->all());
            foreach ($ours as $row) {
                $out = self::isOut($row);
                $rule = BankRules::pick($rules->get($entityId) ?? collect(), $row);
                if ($rule !== null) {
                    $found[$row->id] = ['categoryId' => $rule->category_id, 'counterpartyId' => $rule->counterparty_id, 'count' => 0, 'of' => 0, 'entityId' => (int) $entityId, 'out' => $out, 'rule' => $rule->text, 'ruleAuto' => $rule->auto_post];

                    continue;
                }
                $payee = self::payee($row);
                if ($payee === null) {
                    continue;
                }
                $suggestion = self::most($history[$payee][$out ? 'out' : 'in'] ?? []);
                // Money back from someone we only ever paid is a refund.
                if ($suggestion === null && ! $out && ! isset($history[$payee]['in'])) {
                    $suggestion = self::most($history[$payee]['out'] ?? []);
                }
                if ($suggestion !== null) {
                    $found[$row->id] = [...$suggestion, 'entityId' => (int) $entityId, 'out' => $out, 'rule' => null, 'ruleAuto' => false];
                }
            }
        }

        return $this->usable($found);
    }

    /** What banks write on anyone's line: says how it was paid, not whom. */
    public const GENERIC = [
        'card', 'cards', 'payment', 'payments', 'pay', 'paid', 'purchase', 'transfer', 'transaction', 'transfers', 'sepa', 'swift', 'instant', 'ref', 'reference', 'pos', 'visa', 'mastercard', 'maestro', 'contactless', 'debit', 'credit', 'direct', 'order', 'standing', 'incoming', 'outgoing', 'online', 'bank', 'account', 'iban', 'bic', 'date', 'invoice', 'inv', 'from', 'to', 'for', 'by', 'at', 'the', 'of', 'eur', 'usd', 'gbp', 'uah',
        'compra', 'compras', 'cartao', 'cartão', 'pagamento', 'pag', 'transferencia', 'transferência', 'transf', 'trf', 'debito', 'débito', 'credito', 'crédito', 'directo', 'direto', 'fatura', 'conta', 'de', 'para', 'em', 'do', 'da', 'no', 'na',
        'оплата', 'платіж', 'переказ', 'картка', 'картки', 'карткою', 'карта', 'карты', 'картой', 'купівля', 'покупка', 'списання', 'зарахування', 'рахунок', 'рахунку', 'платеж', 'платёж', 'перевод', 'списание', 'зачисление', 'счет', 'счёт', 'счета', 'від', 'от', 'для', 'на', 'по', 'за', 'грн', 'uah',
    ];

    /**
     * The payee as the bank writes them, without what changes from line to
     * line (dates, card and reference numbers) and words that name nobody.
     * Null when nothing is left.
     */
    public static function payee(BankImportRow $row): ?string
    {
        foreach ([$row->counterparty_name, $row->description] as $text) {
            $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) $text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $name = implode(' ', array_filter($words, fn (string $w) => ! preg_match('/\p{N}/u', $w) && ! in_array($w, self::GENERIC, true)));
            if (mb_strlen($name) >= 3) {
                return $name;
            }
        }

        return null;
    }

    private static function isOut(BankImportRow $row): bool
    {
        return BigDecimal::of($row->amount)->isNegative();
    }

    /**
     * What the lines of these payees became, newest first. A transfer or an
     * invoice payment has no category but counts as a line, so a payee who is
     * mostly something else gets no suggestion.
     *
     * @param  array<string, int>  $payees
     * @return array<string, array<string, list<array{category: int|null, counterparty: int|null}>>> payee => in|out => lines
     */
    private function history(int $entityId, array $payees): array
    {
        $history = [];
        BankImportRow::query()->with('journalEntry:id,type,meta')
            ->whereHas('moneyAccount', fn ($q) => $q->where('entity_id', $entityId))
            ->where('status', 'booked')->whereNotNull('journal_entry_id')
            ->orderByDesc('date')->orderByDesc('id')->limit(self::HISTORY)
            ->get(['id', 'money_account_id', 'date', 'amount', 'description', 'counterparty_name', 'journal_entry_id'])
            ->each(function (BankImportRow $r) use (&$history, $payees) {
                $payee = self::payee($r);
                $side = self::isOut($r) ? 'out' : 'in';
                if ($payee === null || ! isset($payees[$payee]) || count($history[$payee][$side] ?? []) >= self::LATEST) {
                    return;
                }
                $entry = $r->journalEntry;
                $cashflow = $entry !== null && in_array($entry->type, [JournalType::Expense, JournalType::Income], true);
                $history[$payee][$side][] = [
                    'category' => $cashflow && isset($entry->meta['category_id']) ? (int) $entry->meta['category_id'] : null,
                    'counterparty' => $cashflow && isset($entry->meta['counterparty_id']) ? (int) $entry->meta['counterparty_id'] : null,
                ];
            });

        return $history;
    }

    /**
     * The category of more than half of the lines, and the counterparty most
     * of those name.
     *
     * @param  list<array{category: int|null, counterparty: int|null}>  $lines
     * @return array{categoryId: int, counterpartyId: int|null, count: int, of: int}|null
     */
    private static function most(array $lines): ?array
    {
        $category = self::majority(array_column($lines, 'category'));
        if ($category === null) {
            return null;
        }
        $same = array_values(array_filter($lines, fn (array $l) => $l['category'] === $category));

        return [
            'categoryId' => $category,
            'counterpartyId' => self::majority(array_column($same, 'counterparty')),
            'count' => count($same),
            'of' => count($lines),
        ];
    }

    /** @param list<int|null> $ids */
    private static function majority(array $ids): ?int
    {
        $counts = array_count_values(array_map(fn (?int $id) => $id ?? 0, $ids));
        arsort($counts);
        $top = array_key_first($counts);

        return $top !== null && $top !== 0 && count($ids) < $counts[$top] * 2 ? $top : null;
    }

    /**
     * Only what the booking form would accept today (a category may have been
     * turned off, a counterparty archived), with names.
     *
     * @param  array<int, array{categoryId: int, counterpartyId: int|null, count: int, of: int, entityId: int, out: bool, rule: string|null, ruleAuto: bool}>  $found
     * @return array<int, array{categoryId: int, category: string, counterpartyId: int|null, counterparty: string|null, count: int, of: int, refund: bool, rule: string|null, ruleAuto: bool}>
     */
    private function usable(array $found): array
    {
        if ($found === []) {
            return [];
        }
        $ids = array_column($found, 'categoryId');
        $out = GlAccount::query()->categories(AccountType::Expense)->whereKey($ids)->get()->keyBy('id');
        $in = GlAccount::query()->categories(AccountType::Revenue, refunds: true)->whereKey($ids)->get()->keyBy('id');
        $names = Counterparty::query()->active()->whereKey(array_filter(array_column($found, 'counterpartyId')))->pluck('name', 'id');

        $usable = [];
        foreach ($found as $rowId => $s) {
            $category = ($s['out'] ? $out : $in)->get($s['categoryId']);
            if ($category === null || $category->entity_id !== $s['entityId']) {
                continue;
            }
            $name = $s['counterpartyId'] === null ? null : $names->get($s['counterpartyId']);
            $usable[$rowId] = [
                'categoryId' => $category->id,
                'category' => $category->label(),
                'counterpartyId' => $name === null ? null : $s['counterpartyId'],
                'counterparty' => $name,
                'count' => $s['count'],
                'of' => $s['of'],
                'rule' => $s['rule'],
                'ruleAuto' => $s['ruleAuto'],
                // Money in on a cost: the booking must know it is meant.
                'refund' => ! $s['out'] && $category->type === AccountType::Expense,
            ];
        }

        return $usable;
    }
}
