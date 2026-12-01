<?php

namespace App\People;

use App\Enums\Permission;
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
 * Identity and tax document scans. Files are encrypted with the app key
 * before they reach the documents disk, so a leaked bucket or backup holds
 * no readable passport. The person sees and manages their own documents;
 * people managers of the person see, verify and remove them.
 */
final class PersonDocuments
{
    public static function canView(User $user, Person $person): bool
    {
        return PeopleAccess::isSelf($user, $person) || PeopleAccess::can($user, $person, Permission::PeopleManage);
    }

    public static function canManage(User $user, Person $person): bool
    {
        return PeopleAccess::can($user, $person, Permission::PeopleManage);
    }

    /** The person may remove a document of their own until HR verified it. */
    public static function canDelete(User $user, PersonDocument $document): bool
    {
        return self::canManage($user, $document->person)
            || (PeopleAccess::isSelf($user, $document->person) && $document->verified_at === null);
    }

    /**
     * @param  array{type: string, number?: string|null, country?: string|null, issued_on?: string|null, expires_on?: string|null}  $data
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

        activity('people')->causedBy($actor)->performedOn($person)->event('document_uploaded')
            ->withProperties(['document_id' => $document->id, 'type' => $document->type->value])->log('document_uploaded');

        return $document;
    }

    /** Decrypted file contents; every read by someone else is audited. */
    public function contents(User $actor, PersonDocument $document): string
    {
        if (! PeopleAccess::isSelf($actor, $document->person)) {
            activity('people')->causedBy($actor)->performedOn($document->person)->event('document_viewed')
                ->withProperties(['document_id' => $document->id, 'type' => $document->type->value])->log('document_viewed');
        }

        return Crypt::decryptString((string) $this->disk()->get($document->path));
    }

    public function setVerified(User $actor, PersonDocument $document, bool $verified): void
    {
        $document->forceFill([
            'verified_at' => $verified ? now() : null,
            'verified_by_id' => $verified ? $actor->id : null,
        ])->save();

        activity('people')->causedBy($actor)->performedOn($document->person)->event($verified ? 'document_verified' : 'document_unverified')
            ->withProperties(['document_id' => $document->id, 'type' => $document->type->value])->log($verified ? 'document_verified' : 'document_unverified');
    }

    public function delete(User $actor, PersonDocument $document): void
    {
        $path = $document->path;
        $document->delete();
        DB::afterCommit(fn () => $this->disk()->delete($path));

        activity('people')->causedBy($actor)->performedOn($document->person)->event('document_deleted')
            ->withProperties(['document_id' => $document->id, 'type' => $document->type->value])->log('document_deleted');
    }

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('filesystems.documents'));
    }
}
