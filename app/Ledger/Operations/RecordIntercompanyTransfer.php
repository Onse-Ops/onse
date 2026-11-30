<?php

namespace App\Ledger\Operations;

use App\Enums\JournalType;
use App\Ledger\Approvals;
use App\Ledger\ChartOfAccounts;
use App\Ledger\Ledger;
use App\Ledger\LedgerException;
use App\Ledger\LineInput;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Money moves from entity A to entity B. Two linked entries (same
 * group_uuid), each balanced in its own functional currency:
 *
 *   A:  Dr Due from B (receivable)   Cr A's account
 *   B:  Dr B's account               Cr Due to A (payable)
 *
 * The pair is created, posted, reversed and deleted together.
 */
final class RecordIntercompanyTransfer
{
    public function __construct(private readonly Ledger $ledger, private readonly OperationSupport $support) {}

    /**
     * @param  array<string, mixed>  $input  from_entity_id, to_entity_id, date, from_account_id, to_account_id, amount_from, amount_to?, rate_from?, rate_to?, description
     * @param  array<string, mixed>  $extraMeta  merged into both entries' meta (e.g. their source)
     * @return array{0: JournalEntry, 1: JournalEntry}
     */
    public function handle(array $input, User $user, bool $post, ?string $groupUuid = null, array $extraMeta = []): array
    {
        $fromEntity = Entity::query()->findOrFail((int) $input['from_entity_id']);
        $toEntity = Entity::query()->findOrFail((int) $input['to_entity_id']);

        if ($fromEntity->id === $toEntity->id) {
            throw new LedgerException(__('Choose two different entities. Use a transfer for moves within one entity.'), 'to_entity_id');
        }

        $date = CarbonImmutable::parse($input['date'])->startOfDay();
        $from = $this->support->moneyAccount($input['from_account_id'], $fromEntity, 'from_account_id');
        $to = $this->support->moneyAccount($input['to_account_id'], $toEntity, 'to_account_id');

        $amountFrom = $this->support->positiveAmount($input['amount_from'], 'amount_from', $from->currency_code);
        $sameCurrency = $from->currency_code === $to->currency_code;
        $amountTo = $sameCurrency && blank($input['amount_to'] ?? null)
            ? $amountFrom
            : $this->support->positiveAmount($input['amount_to'] ?? null, 'amount_to', $to->currency_code);

        // Same currency: the receivable and the payable must mirror each other.
        if ($sameCurrency && ! $amountTo->isEqualTo($amountFrom)) {
            throw new LedgerException(__('Both accounts use :currency, so the amounts must match. Record a fee as a separate expense.', ['currency' => $from->currency_code]), 'amount_to');
        }

        $rateFrom = $this->support->rate($from->currency_code, $fromEntity, $date, $input['rate_from'] ?? null, 'rate_from');
        $rateTo = $this->support->rate($to->currency_code, $toEntity, $date, $input['rate_to'] ?? null, 'rate_to');
        $description = (string) $input['description'];

        $receivable = ChartOfAccounts::intercompany($fromEntity, $toEntity, true);
        $payable = ChartOfAccounts::intercompany($toEntity, $fromEntity, false);

        $linesA = [
            new LineInput($receivable, true, $from->currency_code, $amountFrom, $rateFrom, null, $description),
            new LineInput($from->glAccount, false, $from->currency_code, $amountFrom, $rateFrom, null, $description),
        ];
        $linesB = [
            new LineInput($to->glAccount, true, $to->currency_code, $amountTo, $rateTo, null, $description),
            new LineInput($payable, false, $to->currency_code, $amountTo, $rateTo, null, $description),
        ];

        $meta = [
            'from_entity_id' => $fromEntity->id,
            'to_entity_id' => $toEntity->id,
            'from_account_id' => $from->id,
            'to_account_id' => $to->id,
            'amount_from' => (string) $amountFrom,
            'amount_to' => (string) $amountTo,
            'rate_from' => filled($input['rate_from'] ?? null) ? (string) $input['rate_from'] : null,
            'rate_to' => filled($input['rate_to'] ?? null) ? (string) $input['rate_to'] : null,
            ...$extraMeta,
        ];

        return DB::transaction(function () use ($fromEntity, $toEntity, $date, $description, $linesA, $linesB, $user, $meta, $post, $groupUuid) {
            if ($groupUuid !== null) {
                // Editing: update both drafts in place, keeping their ids and
                // attachments. The entities of a pair cannot change.
                $pair = JournalEntry::query()->where('group_uuid', $groupUuid)->get()->keyBy('entity_id');
                $a = $pair->get($fromEntity->id);
                $b = $pair->get($toEntity->id);

                if ($a === null || $b === null || $pair->count() !== 2) {
                    throw new LedgerException(__('The entities of an intercompany draft cannot change. Delete it and record a new one.'), 'from_entity_id');
                }

                $a = $this->ledger->updateDraft($a, $date, $description, $linesA, $user, $meta);
                $b = $this->ledger->updateDraft($b, $date, $description, $linesB, $user, $meta);
            } else {
                $uuid = (string) Str::uuid();
                $a = $this->ledger->createDraft($fromEntity, $date, $description, JournalType::Intercompany, $linesA, $user, $meta, $uuid);
                $b = $this->ledger->createDraft($toEntity, $date, $description, JournalType::Intercompany, $linesB, $user, $meta, $uuid);
            }

            if ($post) {
                // The pair posts together or waits together for an approver.
                $approvals = app(Approvals::class);
                $held = collect([$a, $b])->first(fn (JournalEntry $e) => $approvals->needsApproval($e) && ! $approvals->canApprove($e, $user));
                if ($held !== null) {
                    $approvals->requestApproval($held, $user);
                } else {
                    [$a, $b] = $this->ledger->postGroup([$a, $b], $user);
                }
            }

            return [$a, $b];
        });
    }
}
