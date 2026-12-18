<?php

namespace App\People;

use App\Models\Agreement;
use App\Support\Pdf\SafePdf;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * PDF files of an agreement on the private documents disk.
 *
 * Generated agreements: the document PDF on send, then one final PDF with
 * the signatures and the certificate page. Uploaded PDFs are never altered:
 * the final artifact is a certificate bound to the document's SHA-256.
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

    /** Final artifact once everyone has signed. */
    public function generateSigned(Agreement $agreement): void
    {
        $agreement->loadMissing(['signers', 'events.signer', 'entity', 'person', 'counterparty', 'recorder']);
        $view = $agreement->isGenerated() ? 'agreements.document' : 'agreements.certificate';
        $pdf = SafePdf::view($view, [
            'agreement' => $agreement,
            'signers' => $agreement->signers,
            'certificate' => true,
        ])->output();

        $disk = $this->disk($agreement);
        $path = "agreements/{$agreement->entity_id}/{$agreement->id}/signed-".substr(hash('sha256', $pdf), 0, 12).'.pdf';
        $disk->put($path, $pdf);

        $agreement->forceFill(['signed_path' => $path, 'signed_sha256' => hash('sha256', $pdf)])->save();
    }

    private function store(Agreement $agreement, string $name, string $contents): void
    {
        $disk = (string) config('filesystems.documents');
        $path = "agreements/{$agreement->entity_id}/{$agreement->id}/{$name}-".substr(hash('sha256', $contents), 0, 12).'.pdf';
        Storage::disk($disk)->put($path, $contents);

        $agreement->forceFill(['disk' => $disk, 'document_path' => $path, 'document_sha256' => hash('sha256', $contents)])->save();
    }
}
