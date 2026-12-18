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

    /** Decrypted contents are held in memory while the ZIP is written. */
    public const MAX_BYTES = 150 * 1024 * 1024;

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

        $path = tempnam(sys_get_temp_dir(), 'onse-kyc-');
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
        $add = function (string $name, string $contents) use ($zip, $password) {
            $zip->addFromString($name, $contents);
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
        }

        Audit::log('compliance_exported', $entity, [
            'entity_id' => $entity->id,
            'person_ids' => array_values(array_unique($docs->whereIn('id', $exported)->pluck('person_id')->map(fn ($v) => (int) $v)->all())),
            'document_ids' => $exported,
            'encrypted' => $password !== null,
        ], $user, 'compliance');

        return $path;
    }

    /** A folder name without path separators or control characters. */
    private function safe(string $name): string
    {
        $clean = trim((string) preg_replace('/[^\pL\pN .,\'-]+/u', '', $name));

        return $clean !== '' ? Str::limit($clean, 60, '') : 'person';
    }
}
