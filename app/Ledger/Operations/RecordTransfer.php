<?php

namespace App\Ledger\Operations;

use App\Enums\JournalType;
use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\LineInput;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Move money between two accounts of the same entity, possibly converting.
 *
 *   Dr to-account   (amount received)
 *   Cr from-account (amount sent)
 *   Dr/Cr FX gain/loss for any functional-currency difference
 */
final class RecordTransfer
{
    public function __construct(private readonly Ledger $ledger, private readonly OperationSupport $support) {}

    /**
     * @param  array<string, mixed>  $input  entity_id, date, from_account_id, to_account_id, amount_from, amount_to?, rate_from?, rate_to?, description
     */
    public function handle(array $input, User $user, bool $post, ?JournalEntry $draft = null): JournalEntry
    {
        $entity = Entity::query()->findOrFail((int) $input['entity_id']);
        $date = CarbonImmutable::parse($input['date'])->startOfDay();

        $from = $this->support->moneyAccount($input['from_account_id'], $entity, 'from_account_id');
        $to = $this->support->moneyAccount($input['to_account_id'], $entity, 'to_account_id');

        if ($from->id === $to->id) {
            throw new LedgerException(__('Choose two different accounts.'), 'to_account_id');
        }

        $amountFrom = $this->support->positiveAmount($input['amount_from'], 'amount_from', $from->currency_code);
        $sameCurrency = $from->currency_code === $to->currency_code;
        $amountTo = $sameCurrency && blank($input['amount_to'] ?? null)
            ? $amountFrom
            : $this->support->positiveAmount($input['amount_to'] ?? null, 'amount_to', $to->currency_code);

        if ($sameCurrency && ! $amountTo->isEqualTo($amountFrom)) {
            throw new LedgerException(__('Both accounts use :currency, so the amounts must match. Record a fee as a separate expense.', ['currency' => $from->currency_code]), 'amount_to');
        }

        $rateFrom = $this->support->rate($from->currency_code, $entity, $date, $input['rate_from'] ?? null, 'rate_from');
        $rateTo = $sameCurrency ? $rateFrom : $this->support->rate($to->currency_code, $entity, $date, $input['rate_to'] ?? null, 'rate_to');
        $description = (string) $input['description'];

        $sent = $this->support->functional($amountFrom, $rateFrom, $entity);
        $received = $this->support->functional($amountTo, $rateTo, $entity);

        $lines = [
            new LineInput($to->glAccount, true, $to->currency_code, $amountTo, $rateTo, null, $description),
            new LineInput($from->glAccount, false, $from->currency_code, $amountFrom, $rateFrom, null, $description),
        ];
        // Sent more value than received → loss (debit); less → gain (credit).
        if ($fx = $this->support->fxLine($entity, $sent->minus($received), __('Exchange difference', [], 'en'))) {
            $lines[] = $fx;
        }

        $meta = [
            'from_account_id' => $from->id,
            'to_account_id' => $to->id,
            'amount_from' => (string) $amountFrom,
            'amount_to' => (string) $amountTo,
            'rate_from' => filled($input['rate_from'] ?? null) ? (string) $input['rate_from'] : null,
            'rate_to' => filled($input['rate_to'] ?? null) ? (string) $input['rate_to'] : null,
            // Who made it (e.g. bank_import): such entries are changed only where they came from.
            ...(isset($input['source']) ? ['source' => (string) $input['source']] : []),
        ];

        return DB::transaction(function () use ($entity, $date, $description, $lines, $user, $meta, $post, $draft) {
            $entry = $draft
                ? $this->ledger->updateDraft($draft, $date, $description, $lines, $user, $meta)
                : $this->ledger->createDraft($entity, $date, $description, JournalType::Transfer, $lines, $user, $meta);

            return $post ? $this->ledger->post($entry, $user) : $entry;
        });
    }
}
