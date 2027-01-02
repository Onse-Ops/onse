<?php

namespace App\Ledger;

use App\Models\JournalEntry;
use App\Models\User;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Records a form once. On a phone the answer can get lost after the entry was
 * saved, and the person presses the button again. The form's key is saved in
 * the same transaction as the entry, so neither exists without the other.
 */
final class RecordOnce
{
    private const KEEP_DAYS = 7;

    /**
     * @param  string|null  $key  null: nothing to compare with, just record
     * @param  array<string, mixed>  $content  what was sent, to tell a changed form
     * @param  Closure(): JournalEntry  $record
     * @return array{entry: JournalEntry, before: 'same'|'changed'|null} `before`: it was there already, from the same content or another
     */
    public static function handle(User $user, ?string $key, array $content, Closure $record): array
    {
        if ($key === null) {
            return ['entry' => DB::transaction($record), 'before' => null];
        }
        $key = hash('sha256', $key);
        $content = hash('sha256', (string) json_encode($content));

        if ($saved = self::saved($user, $key, $content)) {
            return $saved;
        }

        try {
            $entry = DB::transaction(function () use ($user, $key, $content, $record) {
                $entry = $record();
                DB::table('recorded_forms')->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
                // Sent twice at the same moment: the second waits here, then fails and is undone.
                DB::table('recorded_forms')->insert(['user_id' => $user->id, 'key' => $key, 'content' => $content, 'journal_entry_id' => $entry->id, 'created_at' => now()]);

                return $entry;
            });
        } catch (UniqueConstraintViolationException $e) {
            return self::saved($user, $key, $content) ?? throw $e;
        }

        return ['entry' => $entry, 'before' => null];
    }

    /** @return array{entry: JournalEntry, before: 'same'|'changed'}|null */
    private static function saved(User $user, string $key, string $content): ?array
    {
        $row = DB::table('recorded_forms')->where('user_id', $user->id)->where('key', $key)->first();

        return $row === null ? null : [
            'entry' => JournalEntry::query()->whereKey($row->journal_entry_id)->firstOrFail(),
            'before' => $row->content === $content ? 'same' : 'changed',
        ];
    }
}
