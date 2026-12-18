<?php

namespace App\People;

use App\Models\Person;
use App\Models\PersonDocument;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A person's document scans (identity, address, tax, and compliance papers
 * such as source of funds). Files are encrypted with the app key before
 * they reach the documents disk, so a leaked bucket or backup holds no
 * readable passport. Who may do what: App\Compliance\ComplianceAccess.
 */
final class PersonDocuments
{
    /**
     * @param  array{type: string, entity_id?: int|string|null, number?: string|null, country?: string|null, issued_on?: string|null, expires_on?: string|null, description?: string|null}  $data
     */
    public function store(User $actor, Person $person, UploadedFile $file, array $data): PersonDocument
    {
        $contents = $file->get();
        if ($contents === false || $contents === '') {
            throw ValidationException::withMessages(['file' => __('The file could not be read. Try again.')]);
        }

        $path = 'people/'.$person->id.'/'.Str::random(40).'.enc';
        $this->disk()->put($path, Crypt::encryptString($contents));

        try {
            $document = DB::transaction(fn () => $person->documents()->create([
                'type' => $data['type'],
                'entity_id' => isset($data['entity_id']) ? (int) $data['entity_id'] : null,
                'description' => isset($data['description']) && trim($data['description']) !== '' ? trim($data['description']) : null,
                'number' => isset($data['number']) && trim($data['number']) !== '' ? trim($data['number']) : null,
                'country' => $data['country'] ?? null,
                'issued_on' => $data['issued_on'] ?? null,
                'expires_on' => $data['expires_on'] ?? null,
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

    /** Decrypted file contents; every read by someone else is audited. */
    public function contents(User $actor, PersonDocument $document): string
    {
        if (! PeopleAccess::isSelf($actor, $document->person)) {
            $this->audit('document_viewed', $actor, $document);
        }

        return Crypt::decryptString((string) $this->disk()->get($document->path));
    }

    /**
     * Decrypted contents without an audit line of its own, for callers that
     * log the access themselves (the compliance pack export).
     */
    public function raw(PersonDocument $document): string
    {
        return Crypt::decryptString((string) $this->disk()->get($document->path));
    }

    public function setVerified(User $actor, PersonDocument $document, bool $verified): void
    {
        $document->forceFill([
            'verified_at' => $verified ? now() : null,
            'verified_by_id' => $verified ? $actor->id : null,
        ])->save();

        $this->audit($verified ? 'document_verified' : 'document_unverified', $actor, $document);
    }

    public function delete(User $actor, PersonDocument $document): void
    {
        $path = $document->path;
        $document->delete();
        DB::afterCommit(fn () => $this->disk()->delete($path));

        $this->audit('document_deleted', $actor, $document);
    }

    /**
     * Compliance papers are logged in the compliance area (read with
     * compliance.view), the rest with people as before.
     */
    private function audit(string $event, User $actor, PersonDocument $document): void
    {
        $compliance = $document->isComplianceOnly();
        activity($compliance ? 'compliance' : 'people')->causedBy($actor)->performedOn($document->person)->event($event)
            ->withProperties(array_filter([
                'document_id' => $document->id,
                'type' => $document->type->value,
                'entity_id' => $document->entity_id,
            ], fn ($v) => $v !== null))->log($event);
    }

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('filesystems.documents'));
    }
}
