<?php

namespace App\Compliance;

use App\Audit\Audit;
use App\Models\Entity;
use App\Models\PersonDocument;
use App\Models\User;
use App\People\PersonDocuments;
use App\Support\Pdf\SafePdf;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Localizable;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

/**
 * The compliance pack of a company as one ZIP: a summary PDF (in English,
 * like other documents sent out) plus every current document of each
 * officer and beneficial owner, decrypted. With a password the ZIP is
 * AES-256 encrypted, for sending to a bank or an agent by email.
 */
final class ComplianceExport
{
    use Localizable;

    /** Largest pack served at once (sum of the files, before compression). */
    public const MAX_BYTES = 500 * 1024 * 1024;

    /** Leftovers older than this are removed by sweep() (hourly). */
    public const MAX_AGE_SECONDS = 3600;

    /** Private working folder (not the system temp, not the documents disk). */
    public static function directory(): string
    {
        $dir = storage_path('app/compliance-exports');
        if (! is_dir($dir)) {
            mkdir($dir, 0700, true);
        }

        return $dir;
    }

    /** Removes packs and parts a crashed or aborted request left behind. */
    public static function sweep(): int
    {
        $removed = 0;
        foreach (glob(self::directory().'/*') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < time() - self::MAX_AGE_SECONDS && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    public function __construct(private ComplianceReport $report, private PersonDocuments $documents) {}

    /** Path of a temporary ZIP; the caller sends and deletes it. */
    public function build(User $user, Entity $entity, ?string $password): string
    {
        $report = $this->withLocale('en', fn () => $this->report->build($user, $entity));

        $ids = [];
        foreach ($report['parties'] as $party) {
            foreach ($party['documents'] as $doc) {
                if (! $doc['expired']) {
                    $ids[] = $doc['id'];
                }
            }
        }
        $docs = PersonDocument::query()->with('person')->whereIn('id', $ids)->get()
            // The report already filtered; check again before decrypting anything.
            ->filter(fn (PersonDocument $d) => ComplianceAccess::canViewDocument($user, $d))
            ->keyBy('id');
        if ($docs->sum('size') > self::MAX_BYTES) {
            throw ValidationException::withMessages(['password' => __('The pack is too large to download at once.')]);
        }

        $path = tempnam(self::directory(), 'pack-');
        if ($path === false) {
            throw new RuntimeException('No temporary file');
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create the ZIP');
        }
        if ($password !== null) {
            $zip->setPassword($password);
        }
        // Each decrypted file goes to its own private temp file (the ZIP reads
        // them on close), so memory holds one document at a time.
        $parts = [];
        $add = function (string $name, string $contents) use ($zip, $password, &$parts) {
            $part = tempnam(self::directory(), 'part-');
            if ($part === false || file_put_contents($part, $contents) === false) {
                throw new RuntimeException('Cannot write a temporary file');
            }
            $parts[] = $part;
            $zip->addFile($part, $name);
            if ($password !== null && ! $zip->setEncryptionName($name, ZipArchive::EM_AES_256)) {
                throw new RuntimeException('AES-256 ZIP encryption is not available');
            }
        };

        try {
            $add('summary.pdf', $this->withLocale('en', fn () => SafePdf::view('compliance.summary', [
                'entity' => $entity,
                'report' => $report,
                'generatedAt' => now(),
                'by' => $user->name,
            ])->output()));

            $exported = [];
            foreach ($report['parties'] as $i => $party) {
                $folder = sprintf('%02d %s', $i + 1, $this->safe($party['person']['legalName'] ?? $party['person']['name']));
                foreach ($party['documents'] as $row) {
                    $doc = $docs->get($row['id']);
                    if ($doc === null) {
                        continue;
                    }
                    $ext = strtolower(pathinfo($doc->original_name, PATHINFO_EXTENSION));
                    $ext = preg_match('/^[a-z0-9]{1,5}$/', $ext) === 1 ? '.'.$ext : '';
                    $add($folder.'/'.$doc->type->value.'-'.$doc->id.$ext, $this->documents->raw($doc));
                    $exported[] = $doc->id;
                }
            }

            if ($zip->close() !== true) {
                throw new RuntimeException('Cannot write the ZIP');
            }
        } catch (\Throwable $e) {
            @$zip->close();
            @unlink($path);

            throw $e;
        } finally {
            foreach ($parts as $part) {
                @unlink($part);
            }
        }

        // One line for the record; each person concerned gets their own line
        // naming only their files, so nobody reads who else is in the pack.
        Audit::log('compliance_exported', $entity, [
            'entity_id' => $entity->id,
            'documents' => count($exported),
            'encrypted' => $password !== null,
        ], $user, 'compliance');
        foreach ($docs->whereIn('id', $exported)->groupBy('person_id') as $personId => $theirs) {
            Audit::log('compliance_exported', $entity, [
                'entity_id' => $entity->id,
                'person_ids' => [(int) $personId],
                'document_ids' => $theirs->pluck('id')->map(fn ($v) => (int) $v)->values()->all(),
                'encrypted' => $password !== null,
            ], $user, 'compliance');
        }

        return $path;
    }

    /** A folder name without path separators or control characters. */
    private function safe(string $name): string
    {
        $clean = trim((string) preg_replace('/[^\pL\pN .,\'-]+/u', '', $name));

        return $clean !== '' ? Str::limit($clean, 60, '') : 'person';
    }
}
