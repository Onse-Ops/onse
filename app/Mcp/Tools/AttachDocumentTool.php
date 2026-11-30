<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Models\JournalEntry;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('attach-document')]
#[Description('Keep the source document (invoice, receipt, statement, contract scan) with the transaction it produced: base64 file content, at most 10 MB; PDF, images, Office, CSV or text.')]
class AttachDocumentTool extends OnseTool
{
    private const TYPES = [
        'pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'heic' => 'image/heic',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xls' => 'application/vnd.ms-excel', 'csv' => 'text/csv',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'doc' => 'application/msword', 'txt' => 'text/plain',
    ];

    /** Content types finfo may report for each extension. */
    private const CONTENT = [
        'pdf' => ['application/pdf'],
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'], 'webp' => ['image/webp'],
        'heic' => ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', 'application/octet-stream'],
        'xls' => ['application/vnd.ms-excel', 'application/CDFV2', 'application/x-ole-storage', 'application/octet-stream'],
        'doc' => ['application/msword', 'application/CDFV2', 'application/x-ole-storage', 'application/octet-stream'],
        'csv' => ['text/csv', 'text/plain', 'application/csv'],
        'txt' => ['text/plain'],
    ];

    protected function run(Request $request, User $user): Response
    {
        $entry = JournalEntry::query()->whereKey((int) $request->get('transaction_id'))->first();
        if ($entry === null || ! $user->can(Permission::FinancePost->value, $entry->entity_id)) {
            throw new AuthorizationException;
        }
        $name = mb_substr(basename(trim((string) $request->get('file_name', ''))), 0, 255);
        $ext = mb_strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (! isset(self::TYPES[$ext])) {
            throw new LedgerException(__('Unsupported file type. Use: :types.', ['types' => implode(', ', array_keys(self::TYPES))]), 'file_name');
        }
        $content = base64_decode((string) $request->get('content_base64', ''), true);
        if ($content === false || $content === '') {
            throw new LedgerException(__('content_base64 is not valid base64.'), 'content_base64');
        }
        if (strlen($content) > 10 * 1024 * 1024) {
            throw new LedgerException(__('The file is larger than 10 MB.'), 'content_base64');
        }
        // Like the web upload: the content must match the extension.
        $detected = (string) (new \finfo(FILEINFO_MIME_TYPE))->buffer($content);
        if (! in_array($detected, self::CONTENT[$ext], true)) {
            throw new LedgerException(__('The file content does not match its extension.'), 'content_base64');
        }

        $disk = (string) config('filesystems.documents');
        $path = 'journal/'.$entry->entity_id.'/'.$entry->id.'/'.Str::random(24).'.'.$ext;
        Storage::disk($disk)->put($path, $content);
        try {
            $attachment = $entry->attachments()->create([
                'disk' => $disk, 'path' => $path, 'original_name' => $name, 'mime_type' => self::TYPES[$ext], 'size' => strlen($content), 'uploaded_by' => $user->id,
            ]);
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete($path); // no orphaned files

            throw $e;
        }
        activity('finance')->causedBy($user)->performedOn($entry)->event('attachment_added')->withProperties(['files' => [$name], 'via' => 'mcp'])->log('attachment_added');

        return $this->json(['attachment_id' => $attachment->id, 'transaction_id' => $entry->id]);
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'transaction_id' => $schema->integer()->description('From record-transactions / list-transactions')->required(),
            'file_name' => $schema->string()->description('e.g. invoice-2026-114.pdf')->required(),
            'content_base64' => $schema->string()->required(),
        ];
    }
}
