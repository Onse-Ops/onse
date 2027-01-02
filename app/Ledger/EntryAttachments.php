<?php

namespace App\Ledger;

use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** Files (receipts, statements) kept with an entry. */
final class EntryAttachments
{
    /** Validation of each uploaded file. */
    public const RULES = ['file', 'max:10240', 'mimes:pdf,jpg,jpeg,png,webp,heic,xlsx,xls,csv,docx,doc,txt'];

    /** @param list<UploadedFile> $files */
    public static function add(JournalEntry $entry, array $files, User $user): void
    {
        if ($files === []) {
            return;
        }
        $disk = (string) config('filesystems.documents');

        DB::transaction(function () use ($entry, $files, $user, $disk) {
            foreach ($files as $file) {
                $path = $file->store('journal/'.$entry->entity_id.'/'.$entry->id, ['disk' => $disk]);
                // A local disk says so only here; an entry must not name a file that isn't there.
                throw_if($path === false, \RuntimeException::class, "Could not store an attachment of entry {$entry->id}.");
                // The database forgets an entry that is undone, a disk doesn't.
                DB::afterRollBack(fn () => rescue(fn () => Storage::disk($disk)->delete($path)));
                $entry->attachments()->create([
                    'disk' => $disk,
                    'path' => $path,
                    'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                    'mime_type' => (string) $file->getMimeType(),
                    'size' => (int) $file->getSize(),
                    'uploaded_by' => $user->id,
                ]);
            }

            activity('finance')->causedBy($user)->performedOn($entry)->event('attachment_added')
                ->withProperties(['files' => array_map(fn (UploadedFile $f) => $f->getClientOriginalName(), $files)])
                ->log('attachment_added');
        });
    }
}
