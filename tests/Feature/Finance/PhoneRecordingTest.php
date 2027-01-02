<?php

namespace Tests\Feature\Finance;

use App\Enums\SystemRole;
use App\Models\Attachment;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/** Recording on the go: usual choices, a photo of the receipt, a lost answer. */
class PhoneRecordingTest extends LedgerTestCase
{
    private Entity $books;

    private MoneyAccount $bank;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->books = $this->entity();
        $this->bank = $this->moneyAccount($this->books);
        $this->finance = $this->userWithRole(SystemRole::Finance);
        Storage::fake((string) config('filesystems.documents'));
    }

    /**
     * @param  array<string, mixed>  $with
     * @return TestResponse<Response>
     */
    private function record(array $with = [], ?User $as = null, string $type = 'expense'): TestResponse
    {
        return $this->actingAs($as ?? $this->finance)->post(route('finance.transactions.store', $type), [
            'entity_id' => $this->books->id, 'date' => '2026-01-15', 'money_account_id' => $this->bank->id,
            'category_id' => $this->account($this->books, '6400')->id, 'amount' => '25.50', 'description' => 'Lunch', 'post' => '1', ...$with,
        ]);
    }

    public function test_a_receipt_is_saved_with_the_entry(): void
    {
        $this->record(['files' => [UploadedFile::fake()->image('receipt.jpg')]])->assertSessionHasNoErrors()->assertRedirect();

        $entry = JournalEntry::query()->sole();
        $this->assertTrue($entry->isPosted());
        $file = $entry->attachments()->sole();
        $this->assertSame('receipt.jpg', $file->original_name);
        Storage::disk($file->disk)->assertExists($file->path);
    }

    public function test_a_file_that_is_refused_records_nothing(): void
    {
        $this->record(['files' => [UploadedFile::fake()->create('run.exe', 10)]])->assertSessionHasErrors('files.0');
        $this->record(['files' => [UploadedFile::fake()->create('big.pdf', 10241, 'application/pdf')]])->assertSessionHasErrors('files.0');

        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_when_the_file_cannot_be_stored_the_entry_is_not_there_either(): void
    {
        // A local disk doesn't raise, it says false.
        $disk = (string) config('filesystems.documents');
        $working = Storage::disk($disk);
        Storage::set($disk, \Mockery::mock($working)->shouldReceive('putFileAs')->andReturn(false)->getMock());
        $this->record(['once' => 'a', 'files' => [UploadedFile::fake()->image('receipt.jpg')]])->assertServerError();

        $this->assertSame(0, JournalEntry::query()->count());
        $this->assertSame(0, DB::table('recorded_forms')->count());

        // And the same form works once the disk does.
        Storage::set($disk, $working);
        $this->record(['once' => 'a', 'files' => [UploadedFile::fake()->image('receipt.jpg')]])->assertSessionHasNoErrors();
        $this->assertSame(1, JournalEntry::query()->sole()->attachments()->count());
    }

    public function test_an_entry_that_is_undone_leaves_no_file_behind(): void
    {
        $disk = Storage::disk((string) config('filesystems.documents'));
        $this->record();
        $other = JournalEntry::query()->sole();
        $stored = 0;
        // The same form, recorded by another request while this one stores its photos.
        Attachment::created(function () use ($disk, $other, &$stored) {
            $stored = count($disk->allFiles('journal'));
            DB::table('recorded_forms')->insertOrIgnore(['user_id' => $this->finance->id, 'key' => hash('sha256', 'a'), 'content' => str_repeat('0', 64), 'journal_entry_id' => $other->id, 'created_at' => now()]);
        });

        $this->record(['once' => 'a', 'files' => [UploadedFile::fake()->image('1.jpg'), UploadedFile::fake()->image('2.jpg')]])->assertServerError();

        $this->assertSame(2, $stored);
        $this->assertSame([], $disk->allFiles('journal'));
        $this->assertSame(1, JournalEntry::query()->count());
    }

    public function test_a_changed_form_is_not_taken_for_the_saved_one(): void
    {
        $this->record(['once' => 'form-1', 'amount' => '52', 'post' => '0']);

        $this->record(['once' => 'form-1', 'amount' => '25'])->assertRedirect(route('finance.transactions.show', JournalEntry::query()->sole()))
            ->assertInertiaFlash('toast.type', 'warning');
        $this->assertSame('52.00', number_format((float) JournalEntry::query()->sole()->meta['amount'], 2));
    }

    public function test_old_keys_are_forgotten(): void
    {
        $this->record(['once' => 'form-1']);
        $this->travel(8)->days();
        $this->record(['once' => 'form-2']);

        $this->assertSame(1, DB::table('recorded_forms')->count());
    }

    public function test_a_form_sent_again_is_recorded_once(): void
    {
        $this->record(['once' => 'form-1']);
        $entry = JournalEntry::query()->sole();

        $this->record(['once' => 'form-1'])->assertRedirect(route('finance.transactions.show', $entry))
            ->assertInertiaFlash('toast.type', 'info');
        $this->assertSame(1, JournalEntry::query()->count());

        // Another form with the same content is another purchase.
        $this->record(['once' => 'form-2']);
        $this->record();
        $this->assertSame(3, JournalEntry::query()->count());
    }

    public function test_the_key_of_one_person_means_nothing_for_another(): void
    {
        $this->record(['once' => 'form-1']);
        $this->record(['once' => 'form-1'], $this->userWithRole(SystemRole::Finance));

        $this->assertSame(2, JournalEntry::query()->count());
    }

    public function test_a_refused_form_can_be_corrected_and_sent_again(): void
    {
        $this->record(['once' => 'form-1', 'amount' => '-5'])->assertSessionHasErrors('amount');
        $this->record(['once' => 'form-1'])->assertSessionHasNoErrors();

        $this->assertSame(1, JournalEntry::query()->count());
    }

    public function test_the_demo_takes_no_files(): void
    {
        config(['onse.demo' => true]);

        $this->record(['files' => [UploadedFile::fake()->image('receipt.jpg')]])->assertSessionHasErrors('files');
        $this->assertSame(0, JournalEntry::query()->count());
        $this->record(['files' => []])->assertSessionHasNoErrors();
        $this->actingAs($this->finance)->get(route('finance.transactions.create', 'expense'))
            ->assertInertia(fn ($p) => $p->where('canAttach', false));
    }

    public function test_the_form_knows_what_this_person_usually_records(): void
    {
        $cash = $this->moneyAccount($this->books, name: 'Cash');
        $often = $this->account($this->books, '6400')->id;
        $seldom = $this->account($this->books, '6800')->id;
        $this->record(['category_id' => $seldom]);
        $this->record(['category_id' => $often]);
        $this->record(['category_id' => $often, 'money_account_id' => $cash->id]);
        // Lines booked from an inbox don't count, however many.
        JournalEntry::query()->latest('id')->firstOrFail()->replicate()->forceFill(['number' => 'X', 'status' => 'draft', 'meta' => ['source' => 'bank_import', 'money_account_id' => $this->bank->id, 'category_id' => $seldom]])->save();
        // Neither someone else's entries nor income say anything about it.
        $this->record(['category_id' => $seldom, 'money_account_id' => $this->bank->id], $this->userWithRole(SystemRole::Finance));
        $this->record(['category_id' => $this->account($this->books, '4200')->id], type: 'income');

        $this->actingAs($this->finance)->get(route('finance.transactions.create', 'expense'))->assertInertia(fn ($p) => $p
            ->where('usual.entityId', $this->books->id)
            ->where("usual.accounts.{$this->books->id}", $cash->id)
            ->where("usual.categories.{$this->books->id}", [$often, $seldom]));
        $this->get(route('finance.transactions.create', 'transfer'))->assertInertia(fn ($p) => $p->where('usual', null));
    }

    public function test_books_a_person_may_no_longer_record_in_are_not_named(): void
    {
        $this->record();
        $other = $this->entity('OTHER');
        $this->finance->roleAssignments()->delete();
        $this->finance->assignRole(SystemRole::Finance, $other);
        $this->finance->flushAccess();

        $this->actingAs($this->finance->fresh())->get(route('finance.transactions.create', 'expense'))->assertOk()
            ->assertInertia(fn ($p) => $p->where('usual.entityId', null)->where('usual.accounts', [])->where('usual.categories', []));
    }
}
