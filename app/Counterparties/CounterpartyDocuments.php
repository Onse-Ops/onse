<?php

namespace App\Counterparties;

use App\Audit\Audit;
use App\Enums\CounterpartyDocumentType;
use App\Models\Counterparty;
use App\Models\CounterpartyDocument;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The only writer of counterparty_documents. Files are encrypted with the
 * app key before they reach the documents disk, like company records and
 * ID scans. Audit lines go to the finance area of our company.
 */
final class CounterpartyDocuments
{
    /**
     * @param  array{entity_id: int, type: string, title?: string|null, issued_on?: string|null, expires_on?: string|null}  $data
     */
    public function store(User $actor, Counterparty $counterparty, UploadedFile $file, array $data): CounterpartyDocument
    {
        $contents = $file->get();
        if ($contents === false || $contents === '') {
            throw ValidationException::withMessages(['file' => __('The file could not be read. Try again.')]);
        }

        $path = 'counterparties/'.$counterparty->id.'/documents/'.Str::random(40).'.enc';
        $this->disk()->put($path, Crypt::encryptString($contents));

        try {
            $details = $this->details($data);
            if ($details['title'] === null && $details['type'] === CounterpartyDocumentType::Other->value) {
                // Without a category or a name the file's own name tells them apart.
                $stem = trim(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
                $details['title'] = $stem !== '' ? mb_substr($stem, 0, 160) : null;
            }
            $document = DB::transaction(fn () => CounterpartyDocument::query()->create([
                ...$details,
                'counterparty_id' => $counterparty->id,
                'entity_id' => (int) $data['entity_id'],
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
     * Details only: the file and its company stay as uploaded.
     *
     * @param  array{type: string, title?: string|null, issued_on?: string|null, expires_on?: string|null}  $data
     */
    public function update(User $actor, CounterpartyDocument $document, array $data): void
    {
        $document->fill($this->details($data));
        if ($document->isDirty('expires_on')) {
            $document->expiry_reminded_at = null;
        }
        $changed = array_keys($document->getDirty());
        $document->save();

        if ($changed !== []) {
            $this->audit('document_updated', $actor, $document, ['changed' => array_values(array_diff($changed, ['expiry_reminded_at']))]);
        }
    }

    public function contents(CounterpartyDocument $document): string
    {
        return Crypt::decryptString((string) $this->disk()->get($document->path));
    }

    public function delete(User $actor, CounterpartyDocument $document): void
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
    private function audit(string $event, User $actor, CounterpartyDocument $document, array $extra = []): void
    {
        Audit::log($event, $document->counterparty, [
            'entity_id' => $document->entity_id,
            'document_id' => $document->id,
            'type' => $document->type->value,
            'name' => $document->displayName(),
            ...$extra,
        ], $actor, 'finance');
    }

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('filesystems.documents'));
    }
}
