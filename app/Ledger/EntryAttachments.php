<?php

namespace App\Ledger;

use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Http\UploadedFile;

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

        foreach ($files as $file) {
            $entry->attachments()->create([
                'disk' => $disk,
                'path' => $file->store('journal/'.$entry->entity_id.'/'.$entry->id, ['disk' => $disk]),
                'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                'mime_type' => (string) $file->getMimeType(),
                'size' => (int) $file->getSize(),
                'uploaded_by' => $user->id,
            ]);
        }

        activity('finance')->causedBy($user)->performedOn($entry)->event('attachment_added')
            ->withProperties(['files' => array_map(fn (UploadedFile $f) => $f->getClientOriginalName(), $files)])
            ->log('attachment_added');
    }
}
