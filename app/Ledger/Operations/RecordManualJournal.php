<?php

namespace App\Ledger\Operations;

use App\Enums\JournalType;
use App\Ledger\Approvals;
use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\LineInput;
use App\Ledger\Money;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Free-form balanced journal. Lines may be in several currencies; a tiny
 * functional-currency rounding difference (at most one minor unit per line)
 * is booked to FX gain/loss, anything larger is refused.
 */
final class RecordManualJournal
{
    public function __construct(private readonly Ledger $ledger, private readonly OperationSupport $support) {}

    /**
     * @param  array<string, mixed>  $input  entity_id, date, description, lines: list<{account_id, side, amount, currency?, rate?, counterparty_id?, description?}>
     */
    public function handle(array $input, User $user, bool $post, ?JournalEntry $draft = null): JournalEntry
    {
        $entity = Entity::query()->findOrFail((int) $input['entity_id']);
        $date = CarbonImmutable::parse($input['date'])->startOfDay();
        $description = (string) $input['description'];

        $lines = $this->lines($entity, $date, $description, array_values($input['lines'] ?? []));

        $meta = ['lines' => array_values($input['lines'])];

        return DB::transaction(function () use ($entity, $date, $description, $lines, $user, $meta, $post, $draft) {
            $entry = $draft
                ? $this->ledger->updateDraft($draft, $date, $description, $lines, $user, $meta)
                : $this->ledger->createDraft($entity, $date, $description, JournalType::Manual, $lines, $user, $meta);

            return $post ? app(Approvals::class)->postOrHold($this->ledger, $entry, $user) : $entry;
        });
    }

    /**
     * Rows as ledger lines, balanced to the last minor unit. Errors name the
     * row by its key in $rows ("lines.3.amount").
     *
     * @param  array<int, array<string, mixed>>  $rows  {account_id, side, amount, currency?, rate?, counterparty_id?, description?}
     * @return list<LineInput>
     */
    public function lines(Entity $entity, CarbonImmutable $date, string $description, array $rows): array
    {
        $lines = [];
        $balance = BigDecimal::zero();
        $converted = 0;

        foreach ($rows as $i => $row) {
            $field = "lines.$i";
            $account = GlAccount::query()->where('entity_id', $entity->id)->whereKey((int) ($row['account_id'] ?? 0))->first();
            if ($account === null) {
                throw new LedgerException(__('Choose an account of :entity.', ['entity' => $entity->code]), "$field.account_id");
            }

            $currency = $account->currency_code ?? ($row['currency'] ?? null) ?: $entity->functional_currency;
            $amount = $this->support->positiveAmount($row['amount'] ?? null, "$field.amount", $currency);
            $rate = $this->support->rate($currency, $entity, $date, $row['rate'] ?? null, "$field.rate");
            $debit = ($row['side'] ?? 'debit') === 'debit';

            $lines[] = new LineInput(
                $account, $debit, $currency, $amount, $rate,
                isset($row['counterparty_id']) ? (int) $row['counterparty_id'] : null,
                filled($row['description'] ?? null) ? (string) $row['description'] : $description,
            );

            $functional = Money::convert($amount, $rate, $entity->functional_currency);
            if (! $rate->isEqualTo(1) || $currency !== $entity->functional_currency) {
                $converted++;
            }
            $balance = $debit ? $balance->plus($functional) : $balance->minus($functional);
        }

        if (count($lines) < 2) {
            throw new LedgerException(__('An entry needs at least two lines.'), 'lines');
        }

        if (! $balance->isZero()) {
            // Only converted lines can produce rounding; lines already in the
            // functional currency must balance exactly.
            $tolerance = Money::minorUnit($entity->functional_currency)->multipliedBy($converted);
            if ($balance->abs()->isGreaterThan($tolerance)) {
                throw new LedgerException(__('Debits and credits differ by :diff :currency.', [
                    'diff' => (string) $balance->abs(),
                    'currency' => $entity->functional_currency,
                ]), 'lines');
            }
            // Debits exceed credits by $balance → a credit absorbs it.
            if ($fx = $this->support->fxLine($entity, $balance->negated(), __('Rounding difference', [], 'en'))) {
                $lines[] = $fx;
            }
        }

        return $lines;
    }
}
