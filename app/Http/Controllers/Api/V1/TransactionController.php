<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Integrations\IntegrationAbility;
use App\Ledger\Imports\RecordByReference;
use App\Models\ApiReceipt;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\BatchRunner;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Income, expenses and transfers as drafts or posted (mode). Posting needs
 * the transactions.post ability and still respects the approval limit:
 * above it the entry stays a draft and the approvers are told.
 */
class TransactionController extends ApiController
{
    private const MAX_ITEMS = 200;

    public function store(Request $request): JsonResponse
    {
        $integration = $this->integration($request);
        $user = $this->actor($request);
        $data = $request->validate([
            'mode' => ['nullable', 'in:draft,post'],
            'dry_run' => ['nullable', 'boolean'],
            'atomic' => ['nullable', 'boolean'],
            'create_missing_counterparties' => ['nullable', 'boolean'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_ITEMS],
            'items.*' => ['array'],
            'items.*.external_id' => ['nullable', 'string', 'max:191'],
        ]);
        $post = ($data['mode'] ?? 'draft') === 'post';
        if ($post && ! $integration->allows(IntegrationAbility::PostTransactions)) {
            throw ValidationException::withMessages(['mode' => __('This integration may only create drafts.')]);
        }
        if (! $post && ! $integration->allows(IntegrationAbility::DraftTransactions) && ! $integration->allows(IntegrationAbility::PostTransactions)) {
            abort(403);
        }
        $create = (bool) ($data['create_missing_counterparties'] ?? false);
        $seen = [];

        // validated() keeps only the validated keys of each item: use the input.
        $result = BatchRunner::run(array_values((array) $request->input('items')), function (array $item) use ($integration, $user, $post, $create, &$seen) {
            $ext = isset($item['external_id']) && is_string($item['external_id']) && trim($item['external_id']) !== '' ? trim($item['external_id']) : null;
            if ($ext !== null) {
                $receipt = ApiReceipt::query()->where('integration_id', $integration->id)->where('kind', 'transaction')->where('external_id', $ext)->first();
                if ($receipt !== null || isset($seen[$ext])) {
                    return $this->duplicate($ext, $receipt?->subject_id, $user);
                }
            }
            $entry = app(RecordByReference::class)->handle($item, $user, $post, $create);
            if ($ext !== null) {
                ApiReceipt::query()->create(['integration_id' => $integration->id, 'kind' => 'transaction', 'external_id' => $ext, 'subject_type' => 'journal_entry', 'subject_id' => $entry->id]);
                // Only once saved: a failed item must not make a later copy a "duplicate".
                $seen[$ext] = true;
            }

            return ['external_id' => $ext, 'duplicate' => false, 'id' => $entry->id, 'status' => $entry->status->value, 'number' => $entry->number];
        }, (bool) ($data['dry_run'] ?? false), (bool) ($data['atomic'] ?? false),
            // A concurrent resend lost the race on the receipt's unique key: it is a duplicate.
            function (Throwable $e, array $item) use ($integration, $user) {
                if (! $e instanceof UniqueConstraintViolationException || ! is_string($item['external_id'] ?? null)) {
                    return null;
                }
                $ext = trim($item['external_id']);
                $id = ApiReceipt::query()->where('integration_id', $integration->id)->where('kind', 'transaction')->where('external_id', $ext)->value('subject_id');

                return $this->duplicate($ext, $id === null ? null : (int) $id, $user);
            });

        return response()->json($result, $result['failed'] > 0 && $result['ok'] === 0 ? 422 : 200);
    }

    /** @return array<string, mixed> details only of an entry the integration can still see */
    private function duplicate(string $ext, ?int $entryId, User $user): array
    {
        $entry = $entryId !== null ? JournalEntry::query()->find($entryId) : null;
        if ($entry !== null && ! $user->can(Permission::FinanceView->value, $entry->entity_id)) {
            $entry = null;
        }

        return ['external_id' => $ext, 'duplicate' => true, 'id' => $entry?->id, 'status' => $entry?->status->value, 'number' => $entry?->number];
    }
}
