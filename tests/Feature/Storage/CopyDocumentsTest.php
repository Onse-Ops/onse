<?php

namespace Tests\Feature\Storage;

use App\Models\Entity;
use App\Models\Person;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CopyDocumentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_copies_every_file_and_repoints_records(): void
    {
        $local = Storage::fake('local');
        $s3 = Storage::fake('s3');
        $local->put('journal/1/2/receipt.pdf', 'receipt');
        $local->put('people/3/scan.enc', 'scan');
        $local->put('.gitignore', '*');
        $s3->put('entities/1/logo.png', 'logo');
        $local->put('entities/1/logo.png', 'logo'); // already there: skipped

        $attachment = $this->attachment('local');
        $other = $this->attachment('somewhere-else');
        $agreement = $this->agreement('local');

        $this->artisan('documents:copy', ['to' => 's3'])
            ->expectsOutputToContain('Copied 2, already there 1, failed 0.')
            ->expectsOutputToContain('Repointed 1 attachments and 1 agreements')
            ->assertSuccessful();

        $this->assertSame('receipt', $s3->get('journal/1/2/receipt.pdf'));
        $this->assertSame('scan', $s3->get('people/3/scan.enc'));
        $this->assertFalse($s3->exists('.gitignore'));
        $this->assertTrue($local->exists('journal/1/2/receipt.pdf'), 'the source keeps its copy');

        $this->assertSame('s3', DB::table('attachments')->where('id', $attachment)->value('disk'));
        $this->assertSame('somewhere-else', DB::table('attachments')->where('id', $other)->value('disk'));
        $this->assertSame('s3', DB::table('agreements')->where('id', $agreement)->value('disk'));
    }

    public function test_dry_run_writes_nothing(): void
    {
        Storage::fake('local')->put('journal/1/receipt.pdf', 'receipt');
        $s3 = Storage::fake('s3');
        $attachment = $this->attachment('local');

        $this->artisan('documents:copy', ['to' => 's3', '--dry-run' => true])
            ->expectsOutputToContain('would copy journal/1/receipt.pdf')
            ->assertSuccessful();

        $this->assertFalse($s3->exists('journal/1/receipt.pdf'));
        $this->assertSame('local', DB::table('attachments')->where('id', $attachment)->value('disk'));
    }

    public function test_refuses_unknown_or_identical_disks(): void
    {
        $this->artisan('documents:copy', ['to' => 'local'])->assertFailed();
        $this->artisan('documents:copy', ['to' => 'nowhere'])->assertFailed();
    }

    private function attachment(string $disk): int
    {
        return DB::table('attachments')->insertGetId([
            'attachable_type' => 'journal_entry', 'attachable_id' => 1, 'disk' => $disk,
            'path' => 'journal/1/2/receipt.pdf', 'original_name' => 'receipt.pdf',
            'mime_type' => 'application/pdf', 'size' => 7, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function agreement(string $disk): int
    {
        return DB::table('agreements')->insertGetId([
            'entity_id' => Entity::factory()->create()->id, 'person_id' => Person::factory()->create()->id,
            'type' => 'contract', 'title' => 'Contract', 'disk' => $disk,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
