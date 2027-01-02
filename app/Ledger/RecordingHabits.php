<?php

namespace App\Ledger;

use App\Enums\JournalType;
use App\Models\JournalEntry;
use App\Models\User;

/**
 * What a person usually records, from their own latest entries: fills in the
 * form on a phone. Lines booked from an inbox say nothing about it, their
 * account was given.
 */
final class RecordingHabits
{
    private const LOOK_BACK = 200;

    /**
     * @param  list<int>  $entityIds  where they may post
     * @return array{entityId: int|null, accounts: array<int, int>, categories: array<int, list<int>>} by entity id; categories most used first
     */
    public static function of(User $user, JournalType $type, array $entityIds): array
    {
        $entityId = null;
        $accounts = [];
        $counts = [];

        $entries = JournalEntry::query()->where('created_by', $user->id)->where('type', $type)->whereIn('entity_id', $entityIds)
            ->whereNull('meta->source')
            ->latest('id')->limit(self::LOOK_BACK)->get(['id', 'entity_id', 'meta']);

        foreach ($entries as $entry) {
            $id = $entry->entity_id;
            $entityId ??= $id;
            $accounts[$id] ??= (int) ($entry->meta['money_account_id'] ?? 0);
            if (isset($entry->meta['category_id'])) {
                $category = (int) $entry->meta['category_id'];
                $counts[$id][$category] = ($counts[$id][$category] ?? 0) + 1;
            }
        }

        return [
            'entityId' => $entityId,
            'accounts' => $accounts,
            'categories' => array_map(function (array $byCategory) {
                arsort($byCategory); // stable: of two as frequent, the latest first

                return array_keys($byCategory);
            }, $counts),
        ];
    }
}
