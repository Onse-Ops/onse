<?php

namespace App\Mcp\Tools;

use App\Ledger\EntryChanges;
use App\Models\JournalEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('manage-transactions')]
#[Description('Finish or undo entries in the books: post a draft, reverse a posted entry (a mirror entry on the given date, default today), delete a draft, or correct the description of a posted entry (only that; the former text is kept in its history). Both sides of an intercompany transfer are always posted, reversed or deleted together. Payroll entries are changed from their payroll run, bank inbox drafts by reopening the line (book-bank-lines), and entries above the approval limit must be posted by a second person with approval rights. Find entry ids with list-transactions.')]
class ManageTransactionsTool extends BatchTool
{
    public const ACTIONS = ['post', 'reverse', 'delete', 'describe'];

    protected function item(array $item, User $user, Request $request): array
    {
        $data = $this->validate($item, [
            'entry' => ['required', 'integer'],
            'action' => ['required', 'in:'.implode(',', self::ACTIONS)],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:255'],
            'description' => ['required_if:action,describe', 'nullable', 'string', 'max:500'],
        ]);
        // Unknown and inaccessible entries get the same answer.
        $entry = JournalEntry::query()->whereKey((int) $data['entry'])->first();
        if ($entry === null) {
            throw new AuthorizationException;
        }
        $changes = app(EntryChanges::class);

        return match ($data['action']) {
            'post' => ['entries' => array_map(fn (JournalEntry $e) => $this->summary($e), $changes->post($entry, $user))],
            'reverse' => ['reversal' => $this->summary($changes->reverse($entry, isset($data['date']) ? CarbonImmutable::parse($data['date'])->startOfDay() : null, $user, $data['reason'] ?? null))]
                + ($entry->group_uuid !== null ? ['note' => __('The intercompany sibling was reversed too.')] : []),
            'describe' => ['entry' => $this->summary($changes->describe($entry, (string) $data['description'], $user))],
            default => ['deleted' => $changes->delete($entry, $user)],
        };
    }

    /** @return array<string, mixed> */
    private function summary(JournalEntry $entry): array
    {
        return ['id' => $entry->id, 'entity_id' => $entry->entity_id, 'number' => $entry->number, 'status' => $entry->status->value, 'date' => $entry->date->toDateString()];
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'entry' => $schema->integer()->description('Entry id (list-transactions).')->required(),
            'action' => $schema->string()->enum(self::ACTIONS)->required(),
            'date' => $schema->string()->description('Reversal date YYYY-MM-DD (reverse only; default today, not before the entry; leave it out for a value update, which is reversed on its own day).'),
            'reason' => $schema->string()->description('Why it is reversed: always give one, it is shown on the Reversals page.'),
            'description' => $schema->string()->description('The corrected description (describe only, posted entries; drafts are edited in their form).'),
        ];
    }
}
