<?php

namespace App\Support\Holding;

use App\Audit\Audit;
use App\Enums\EntityDocumentType;
use App\Models\Entity;
use App\Models\EntityDocument;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Company records (certificate of incorporation, articles, extracts…).
 * Files are encrypted with the app key before they reach the documents disk,
 * like ID scans, so the bucket or a backup holds nothing readable. Readers
 * of the company see them; its managers upload, edit and remove them.
 */
final class EntityDocuments
{
    /**
     * @param  array{type: string, title?: string|null, issued_on?: string|null, expires_on?: string|null}  $data
     */
    public function store(User $actor, Entity $entity, UploadedFile $file, array $data): EntityDocument
    {
        $contents = $file->get();
        if ($contents === false || $contents === '') {
            throw ValidationException::withMessages(['file' => __('The file could not be read. Try again.')]);
        }

        $path = 'entities/'.$entity->id.'/documents/'.Str::random(40).'.enc';
        $this->disk()->put($path, Crypt::encryptString($contents));

        try {
            $details = $this->details($data);
            if ($details['title'] === null && $details['type'] === EntityDocumentType::Other->value) {
                // Without a category or a name the file's own name tells them apart.
                $stem = trim(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
                $details['title'] = $stem !== '' ? mb_substr($stem, 0, 160) : null;
            }
            $document = DB::transaction(fn () => $entity->documents()->create([
                ...$details,
                'path' => $path,
                'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                'mime' => (string) ($file->getMimeType() ?? 'application/octet-stream'),
                'size' => strlen($contents),
                'uploaded_by_id' => $actor->id,
            ]));
        } catch (\Throwable $e) {
            $this->disk()->delete($path);

            throw $e;
        }

        $this->audit('document_uploaded', $actor, $document);

        return $document;
    }

    /**
     * @param  array{type: string, title?: string|null, issued_on?: string|null, expires_on?: string|null}  $data
     */
    public function update(User $actor, EntityDocument $document, array $data): void
    {
        $document->fill($this->details($data));
        if ($document->isDirty('expires_on')) {
            // A new expiry date gets its own reminder.
            $document->expiry_reminded_at = null;
        }
        $changed = array_keys($document->getDirty());
        $document->save();

        if ($changed !== []) {
            $this->audit('document_updated', $actor, $document, ['changed' => array_values(array_diff($changed, ['expiry_reminded_at']))]);
        }
    }

    public function contents(EntityDocument $document): string
    {
        return Crypt::decryptString((string) $this->disk()->get($document->path));
    }

    public function delete(User $actor, EntityDocument $document): void
    {
        $path = $document->path;
        $document->delete();
        DB::afterCommit(fn () => $this->disk()->delete($path));

        $this->audit('document_deleted', $actor, $document);
    }

    /**
     * @param  array{type: string, title?: string|null, issued_on?: string|null, expires_on?: string|null}  $data
     * @return array<string, mixed>
     */
    private function details(array $data): array
    {
        $title = trim((string) ($data['title'] ?? ''));

        return [
            'type' => $data['type'],
            'title' => $title !== '' ? $title : null,
            'issued_on' => $data['issued_on'] ?? null,
            'expires_on' => $data['expires_on'] ?? null,
        ];
    }

    /** @param  array<string, mixed>  $extra */
    private function audit(string $event, User $actor, EntityDocument $document, array $extra = []): void
    {
        Audit::log($event, $document->entity, [
            'document_id' => $document->id,
            'type' => $document->type->value,
            'name' => $document->displayName(),
            ...$extra,
        ], $actor, 'holding');
    }

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('filesystems.documents'));
    }
}
