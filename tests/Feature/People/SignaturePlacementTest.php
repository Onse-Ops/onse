<?php

namespace Tests\Feature\People;

use App\Counterparties\CounterpartyDocuments;
use App\Models\Agreement;
use App\Models\Counterparty;
use App\Models\CounterpartyDocument;
use App\Models\Entity;
use App\Models\EntityOfficer;
use App\Models\Person;
use App\Models\User;
use App\Notifications\SignatureCode;
use App\Notifications\SignatureRequested;
use App\People\AgreementDocuments;
use App\Support\Pdf\PdfStamper;
use App\Support\Pdf\SafePdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Signature boxes on an uploaded PDF, stamped into a copy with qpdf when everyone has signed. */
class SignaturePlacementTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private User $owner;

    private Entity $entity;

    private Person $director;

    private Counterparty $bank;

    protected function setUp(): void
    {
        parent::setUp();
        if (! Process::run([(string) config('onse.qpdf'), '--version'])->successful()) {
            $this->markTestSkipped('qpdf is not installed.');
        }
        Storage::fake('local');
        config(['filesystems.documents' => 'local']);
        Notification::fake();

        $this->owner = $this->owner();
        $this->entity = Entity::factory()->create(['name' => 'Onse']);
        $this->director = Person::factory()->create(['legal_name' => 'Dan Director', 'email' => 'dan@example.com']);
        EntityOfficer::query()->create(['entity_id' => $this->entity->id, 'person_id' => $this->director->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2020-01-01']);
        $this->bank = Counterparty::query()->create(['name' => 'Big Bank', 'kind' => 'vendor']);
    }

    /** A two-page form: A4 portrait, then a page turned sideways with /Rotate. */
    private function form(): string
    {
        $dir = storage_path('framework/testing-pdf');
        File::ensureDirectoryExists($dir);
        File::put("$dir/a.pdf", SafePdf::html('<p>Account opening form</p><p style="page-break-before: always">Page two</p>', 595.28, 841.89));
        Process::run([(string) config('onse.qpdf'), "$dir/a.pdf", '--rotate=+90:2', "$dir/b.pdf"])->throw();
        $pdf = File::get("$dir/b.pdf");
        File::deleteDirectory($dir);

        return $pdf;
    }

    private function draft(?string $pdf = null): Agreement
    {
        $this->actingAs($this->owner)->post(route('people.agreements.store'), [
            'entity_id' => $this->entity->id, 'counterparty_id' => $this->bank->id, 'type' => 'other', 'title' => 'Account opening form',
            'auto_renew' => false, 'sequential' => true,
            'document' => UploadedFile::fake()->createWithContent('form.pdf', $pdf ?? $this->form()),
            'signers' => [['role' => 'company', 'person_id' => $this->director->id, 'name' => 'x', 'email' => 'dan@example.com']],
        ])->assertSessionHasNoErrors();

        return Agreement::query()->latest('id')->firstOrFail();
    }

    /** @param  list<array<string, mixed>>  $boxes */
    private function place(Agreement $agreement, array $boxes): TestResponse
    {
        return $this->actingAs($this->owner)->put(route('people.agreements.placements.update', $agreement), ['placements' => $boxes]);
    }

    private function signAsDirector(): void
    {
        $token = null;
        Notification::assertSentTo(new AnonymousNotifiable, SignatureRequested::class, function (SignatureRequested $n) use (&$token) {
            $token = basename($n->url);

            return true;
        });
        $this->post(route('sign.code', $token))->assertSessionHasNoErrors();
        $code = null;
        Notification::assertSentTo(new AnonymousNotifiable, SignatureCode::class, function (SignatureCode $n) use (&$code) {
            $code = $n->code;

            return true;
        });
        $this->post(route('sign.submit', $token), ['code' => $code, 'type' => 'drawn', 'image' => self::PNG, 'consent' => '1'])->assertSessionHasNoErrors();
    }

    public function test_signatures_are_stamped_into_the_form_and_filed_as_one_document(): void
    {
        $agreement = $this->draft();
        $this->actingAs($this->owner)->get(route('people.agreements.placements', $agreement))
            ->assertInertia(fn (Assert $page) => $page->component('people/agreements/placements')->where('available', true)->where('digitallySigned', false)->has('signers', 1));

        $this->place($agreement, [
            ['signer' => 1, 'kind' => 'signature', 'page' => 1, 'x' => 0.1, 'y' => 0.8, 'w' => 0.3, 'h' => 0.05],
            ['signer' => 1, 'kind' => 'name', 'page' => 1, 'x' => 0.1, 'y' => 0.86, 'w' => 0.3, 'h' => 0.02],
            ['signer' => 1, 'kind' => 'date', 'page' => 2, 'x' => 0.6, 'y' => 0.5, 'w' => 0.2, 'h' => 0.03],
        ])->assertSessionHasNoErrors();
        $this->assertCount(3, $agreement->fresh()->placements ?? []);

        $this->actingAs($this->owner)->post(route('people.agreements.send', $agreement))->assertSessionHasNoErrors();
        $this->signAsDirector();

        $agreement->refresh();
        $this->assertSame('signed', $agreement->status->value);
        $this->assertTrue($agreement->stamped);

        // Both form pages, stamped, then the certificate; the upload itself is untouched.
        $documents = app(AgreementDocuments::class);
        $signed = (string) $documents->disk($agreement)->get((string) $agreement->signed_path);
        $stamper = app(PdfStamper::class);
        $this->assertGreaterThanOrEqual(3, $stamper->pageCount($signed));
        $this->assertSame($agreement->document_sha256, hash('sha256', (string) $documents->disk($agreement)->get((string) $agreement->document_path)));
        $this->assertNotSame($agreement->document_sha256, $agreement->signed_sha256);

        // Filed with the bank's papers as one file: the signed form.
        $filed = CounterpartyDocument::query()->sole();
        $this->assertSame('other', $filed->type);
        $this->assertSame($signed, app(CounterpartyDocuments::class)->contents($filed));

        $this->actingAs($this->owner)->get(route('people.agreements.show', $agreement))
            ->assertInertia(fn (Assert $page) => $page->where('agreement.stamped', true));
    }

    public function test_boxes_are_checked_against_the_file_and_the_signers(): void
    {
        $agreement = $this->draft();
        $box = ['signer' => 1, 'kind' => 'signature', 'page' => 1, 'x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.05];

        $this->place($agreement, [[...$box, 'page' => 3]])->assertSessionHasErrors('placements.0');
        $this->place($agreement, [[...$box, 'signer' => 2]])->assertSessionHasErrors('placements.0');
        $this->place($agreement, [[...$box, 'x' => 0.9]])->assertSessionHasErrors('placements.0');
        $this->place($agreement, [[...$box, 'kind' => 'stamp']])->assertSessionHasErrors('placements.0');
        $this->assertNull($agreement->fresh()->placements);

        // A new file drops the boxes placed on the old one.
        $this->place($agreement, [$box])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post(route('people.agreements.update', $agreement), [
            '_method' => 'put', 'entity_id' => $this->entity->id, 'counterparty_id' => $this->bank->id, 'type' => 'other', 'title' => 'Account opening form v2',
            'auto_renew' => false, 'sequential' => true, 'document' => UploadedFile::fake()->createWithContent('v2.pdf', $this->form()),
            'signers' => [['role' => 'company', 'person_id' => $this->director->id, 'name' => 'x', 'email' => 'dan@example.com']],
        ])->assertSessionHasNoErrors();
        $this->assertNull($agreement->fresh()->placements);
    }

    public function test_boxes_follow_their_signer_when_signers_change(): void
    {
        $director = ['role' => 'company', 'person_id' => $this->director->id, 'name' => 'x', 'email' => 'dan@example.com'];
        $banker = ['role' => 'counterparty', 'name' => 'Bea Banker', 'email' => 'bea@bank.example'];
        $form = $this->form();
        $agreement = $this->draft($form);
        $update = fn (array $signers) => $this->actingAs($this->owner)->post(route('people.agreements.update', $agreement), [
            '_method' => 'put', 'entity_id' => $this->entity->id, 'counterparty_id' => $this->bank->id, 'type' => 'other', 'title' => 'Account opening form',
            'auto_renew' => false, 'sequential' => true, 'signers' => $signers,
        ])->assertSessionHasNoErrors();
        $update([$director, $banker]);
        $this->place($agreement, [
            ['signer' => 1, 'kind' => 'signature', 'page' => 1, 'x' => 0.1, 'y' => 0.8, 'w' => 0.3, 'h' => 0.05],
            ['signer' => 2, 'kind' => 'date', 'page' => 1, 'x' => 0.6, 'y' => 0.8, 'w' => 0.2, 'h' => 0.03],
        ])->assertSessionHasNoErrors();

        // The director leaves: the banker moves to position 1 and keeps their own box only.
        $update([$banker]);
        $this->assertSame([['signer' => 1, 'kind' => 'date']], array_map(fn (array $p) => ['signer' => $p['signer'], 'kind' => $p['kind']], $agreement->fresh()->placements ?? []));
    }

    public function test_every_signer_in_onse_needs_a_signature_box_once_there_are_boxes(): void
    {
        $agreement = $this->draft();
        $this->place($agreement, [['signer' => 1, 'kind' => 'date', 'page' => 1, 'x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.03]])->assertSessionHasNoErrors();

        $this->actingAs($this->owner)->post(route('people.agreements.send', $agreement))->assertSessionHasErrors('placements');
        $this->assertSame('draft', $agreement->fresh()->status->value);
    }

    public function test_a_password_protected_pdf_cannot_take_boxes(): void
    {
        $form = $this->form();
        $dir = storage_path('framework/testing-pdf');
        File::ensureDirectoryExists($dir);
        File::put("$dir/in.pdf", $form);
        Process::run([(string) config('onse.qpdf'), '--encrypt', 'user', 'owner', '256', '--', "$dir/in.pdf", "$dir/locked.pdf"])->throw();
        $agreement = $this->draft(File::get("$dir/locked.pdf"));
        File::deleteDirectory($dir);

        $this->place($agreement, [['signer' => 1, 'kind' => 'signature', 'page' => 1, 'x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.05]])
            ->assertSessionHasErrors('placements');
    }

    public function test_when_stamping_fails_the_certificate_still_records_the_signatures(): void
    {
        $agreement = $this->draft();
        $this->place($agreement, [['signer' => 1, 'kind' => 'signature', 'page' => 1, 'x' => 0.1, 'y' => 0.8, 'w' => 0.3, 'h' => 0.05]])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post(route('people.agreements.send', $agreement))->assertSessionHasNoErrors();

        // qpdf disappears before the last signature.
        config(['onse.qpdf' => '/nonexistent/qpdf']);
        $this->signAsDirector();

        $agreement->refresh();
        $this->assertSame('signed', $agreement->status->value);
        $this->assertFalse($agreement->stamped);
        $this->assertNotNull($agreement->signed_path);
        // The upload and its certificate, as before boxes existed.
        $this->assertSame(2, CounterpartyDocument::query()->count());
    }
}
