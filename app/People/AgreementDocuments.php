<?php

namespace App\People;

use App\Enums\AgreementStatus;
use App\Models\Agreement;
use App\Support\Pdf\PdfStamper;
use App\Support\Pdf\SafePdf;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * PDF files of an agreement on the private documents disk.
 *
 * Generated agreements: the document PDF on send, then one final PDF with
 * the signatures and the certificate page. Uploaded PDFs are never altered:
 * the final artifact is a certificate bound to the document's SHA-256, or,
 * when the sender placed signature boxes, a copy with the signatures
 * stamped in followed by that certificate.
 */
final class AgreementDocuments
{
    public function disk(Agreement $agreement): Filesystem
    {
        return Storage::disk($agreement->disk ?? (string) config('filesystems.documents'));
    }

    /** Render the frozen HTML to the PDF that gets signed. */
    public function generateDocument(Agreement $agreement): void
    {
        $pdf = SafePdf::view('agreements.document', ['agreement' => $agreement, 'signers' => collect(), 'certificate' => false])->output();
        $this->store($agreement, 'document', $pdf);
    }

    public function storeUpload(Agreement $agreement, string $contents): void
    {
        $this->store($agreement, 'document', $contents);
    }

    /** Recompute the stored document's hash (tamper check before signing). */
    public function currentHash(Agreement $agreement): ?string
    {
        if ($agreement->document_path === null || ! $this->disk($agreement)->exists($agreement->document_path)) {
            return null;
        }

        return hash('sha256', (string) $this->disk($agreement)->get($agreement->document_path));
    }

    /**
     * Final artifact once everyone has signed: the signed document
     * (generated) or the certificate (upload). Signature boxes are stamped
     * afterwards by stampSigned, outside the signing transaction.
     */
    public function generateSigned(Agreement $agreement): void
    {
        $agreement->loadMissing(['signers', 'events.signer', 'entity', 'person', 'counterparty', 'recorder']);
        $view = $agreement->isGenerated() ? 'agreements.document' : 'agreements.certificate';
        $this->storeSigned($agreement, SafePdf::view($view, ['agreement' => $agreement, 'signers' => $agreement->signers, 'certificate' => true, 'stamped' => false])->output(), false);
    }

    /**
     * Replace the certificate of a signed upload with the upload stamped with
     * its signature boxes, followed by the certificate. Without boxes, or if
     * stamping fails (reported), the certificate stays: the signatures stand.
     */
    public function stampSigned(Agreement $agreement): void
    {
        if ($agreement->isGenerated() || $agreement->isRecorded() || $agreement->stamped || ($agreement->placements ?? []) === []
            || $agreement->status !== AgreementStatus::Signed) {
            return;
        }
        $agreement->loadMissing(['signers', 'events.signer', 'entity', 'person', 'counterparty', 'recorder']);
        $certificate = SafePdf::view('agreements.certificate', ['agreement' => $agreement, 'signers' => $agreement->signers, 'certificate' => true, 'stamped' => true])->output();

        try {
            $pdf = $this->stamped($agreement, $certificate);
        } catch (\Throwable $e) {
            report($e);

            return;
        }
        $this->storeSigned($agreement, $pdf, true);
    }

    private function storeSigned(Agreement $agreement, string $pdf, bool $stamped): void
    {
        $disk = $this->disk($agreement);
        $path = "agreements/{$agreement->entity_id}/{$agreement->id}/signed-".substr(hash('sha256', $pdf), 0, 12).'.pdf';
        $disk->put($path, $pdf);

        $agreement->forceFill(['signed_path' => $path, 'signed_sha256' => hash('sha256', $pdf), 'stamped' => $stamped])->save();
    }

    /** The uploaded PDF with each signer's boxes filled in, then the certificate pages. */
    private function stamped(Agreement $agreement, string $certificate): string
    {
        $stamper = app(PdfStamper::class);
        $placements = app(SignaturePlacements::class);
        $original = (string) $this->disk($agreement)->get((string) $agreement->document_path);
        $pages = array_values(array_unique(array_map(fn (array $p) => $p['page'], $agreement->placements ?? [])));

        $signed = $stamper->stamp($original, $pages, fn (int $page, float $w, float $h) => $placements->overlay($agreement, $agreement->signers, $page, $w, $h));

        return $stamper->append($signed, $certificate);
    }

    private function store(Agreement $agreement, string $name, string $contents): void
    {
        $disk = (string) config('filesystems.documents');
        $path = "agreements/{$agreement->entity_id}/{$agreement->id}/{$name}-".substr(hash('sha256', $contents), 0, 12).'.pdf';
        Storage::disk($disk)->put($path, $contents);

        $agreement->forceFill(['disk' => $disk, 'document_path' => $path, 'document_sha256' => hash('sha256', $contents)])->save();
    }
}
