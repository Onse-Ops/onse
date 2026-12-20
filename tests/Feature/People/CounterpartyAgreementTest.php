<?php

namespace Tests\Feature\People;

use App\Audit\ActivityRecord;
use App\Counterparties\CounterpartyDocuments;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\PendingSignaturesTool;
use App\Models\Agreement;
use App\Models\AgreementTemplate;
use App\Models\Counterparty;
use App\Models\CounterpartyDocument;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\EntityOfficer;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use App\Notifications\SignatureCode;
use App\Notifications\SignatureRequested;
use App\People\AgreementRenderer;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Agreements with a vendor or customer: signed by our company and their contact, filed with their papers. */
class CounterpartyAgreementTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private Entity $entity;

    private Person $director;

    private Counterparty $acme;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.documents' => 'local']);
        Notification::fake();

        $this->owner = $this->owner();
        $this->entity = Entity::factory()->create(['name' => 'Onse', 'legal_name' => 'Onse Holding Ltd']);
        $this->director = Person::factory()->create(['legal_name' => 'Dan Director', 'email' => 'dan@example.com']);
        EntityOfficer::query()->create(['entity_id' => $this->entity->id, 'person_id' => $this->director->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2020-01-01']);
        $this->acme = Counterparty::query()->create(['name' => 'Acme GmbH', 'kind' => 'vendor', 'tax_id' => 'DE123456789', 'address' => 'Hauptstr. 1, Berlin', 'country' => 'DE', 'email' => 'legal@acme.test']);
    }

    /** @param list<string> $permissions */
    private function userWith(array $permissions, ?Entity $entity = null): User
    {
        $role = Role::create(['name' => 'r'.uniqid(), 'label' => 'r']);
        $role->syncPermissions($permissions);

        return User::factory()->withRole($role, $entity)->create();
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        $template = AgreementTemplate::query()->firstOrCreate(['name' => 'Services'], [
            'type' => 'service_agreement',
            'body' => '<p>{{entity.legal_name}} and {{counterparty.name}} ({{counterparty.tax_id}}, {{counterparty.country}}). Signed by {{signatory.name}}.</p>',
        ]);

        return array_merge([
            'entity_id' => $this->entity->id, 'counterparty_id' => $this->acme->id, 'template_id' => $template->id,
            'type' => 'service_agreement', 'title' => 'Services agreement — Acme', 'auto_renew' => false, 'sequential' => true,
            'expiry_date' => '2030-12-31',
            'signers' => [
                ['role' => 'counterparty', 'name' => 'Clara Contact', 'email' => 'Clara@Acme.test'],
                ['role' => 'company', 'person_id' => $this->director->id, 'name' => 'x', 'email' => 'dan@example.com'],
            ],
        ], $overrides);
    }

    private function draft(array $overrides = [], ?User $as = null): Agreement
    {
        $this->actingAs($as ?? $this->owner)->post(route('people.agreements.store'), $this->payload($overrides))->assertSessionHasNoErrors();

        return Agreement::query()->latest('id')->firstOrFail();
    }

    private function tokenFor(string $email): string
    {
        $token = null;
        Notification::assertSentTo(new AnonymousNotifiable, SignatureRequested::class, function (SignatureRequested $n, $channels, $notifiable) use ($email, &$token) {
            if (array_key_exists($email, (array) $notifiable->routes['mail'])) {
                $token = basename($n->url);
            }

            return true;
        });

        return (string) $token;
    }

    private function codeFor(string $email): string
    {
        $code = null;
        Notification::assertSentTo(new AnonymousNotifiable, SignatureCode::class, function (SignatureCode $n, $channels, $notifiable) use ($email, &$code) {
            if (array_key_exists($email, (array) $notifiable->routes['mail'])) {
                $code = $n->code;
            }

            return true;
        });

        return (string) $code;
    }

    private function signAs(string $email): TestResponse
    {
        $token = $this->tokenFor($email);
        $this->post(route('sign.code', $token))->assertSessionHasNoErrors();

        return $this->post(route('sign.submit', $token), ['code' => $this->codeFor($email), 'type' => 'drawn', 'image' => self::PNG, 'consent' => '1']);
    }

    public function test_counterparty_agreement_is_e_signed_by_both_sides_and_filed_once(): void
    {
        $agreement = $this->draft();

        $this->assertNull($agreement->person_id);
        $this->assertSame($this->acme->id, $agreement->counterparty_id);
        $this->assertSame('Acme GmbH', $agreement->partyName());
        $this->assertStringContainsString('Onse Holding Ltd and Acme GmbH (DE123456789, Germany). Signed by Dan Director.', (string) $agreement->body_html);
        $signers = $agreement->signers()->get();
        $this->assertSame(['counterparty', 'company'], $signers->pluck('role')->all());
        $this->assertNull($signers[0]->person_id);
        $this->assertSame('clara@acme.test', $signers[0]->email);

        $this->post(route('people.agreements.send', $agreement))->assertSessionHasNoErrors();
        $this->assertSame('sent', $agreement->fresh()->status->value);

        // Their contact signs through the emailed link and code, no account.
        auth()->logout();
        $this->signAs('clara@acme.test')->assertSessionHasNoErrors();
        $this->assertSame('partially_signed', $agreement->fresh()->status->value);
        $this->assertSame(0, CounterpartyDocument::query()->count());

        $this->signAs('dan@example.com')->assertSessionHasNoErrors();
        $agreement->refresh();
        $this->assertSame('signed', $agreement->status->value);

        $doc = CounterpartyDocument::query()->sole();
        $this->assertSame($agreement->id, $doc->agreement_id);
        $this->assertSame($this->acme->id, $doc->counterparty_id);
        $this->assertSame($this->entity->id, $doc->entity_id);
        // Filed with the agreement's own type.
        $this->assertSame('service_agreement', $doc->type);
        $this->assertSame('Services agreement — Acme', $doc->title);
        $this->assertSame('2030-12-31', $doc->expires_on?->toDateString());
        $this->assertNull($doc->uploaded_by_id, 'completed by the last signer');

        // Encrypted at rest; the content is the signed PDF the agreement serves.
        $disk = Storage::disk('local');
        $stored = (string) $disk->get($doc->path);
        $this->assertStringNotContainsString('%PDF', $stored);
        $this->assertSame((string) $disk->get((string) $agreement->signed_path), Crypt::decryptString($stored));
        $this->assertTrue(ActivityRecord::query()->where('event', 'document_uploaded')->where('subject_id', $this->acme->id)->exists());

        // Filing again changes nothing.
        $this->assertNull(app(CounterpartyDocuments::class)->fileAgreement($agreement));
        $this->assertSame(1, CounterpartyDocument::query()->count());

        // Finance reads the filed copy, but only agreement managers change it.
        $finance = $this->userWith(['finance.view', 'finance.post'], $this->entity);
        $this->actingAs($finance)->get(route('finance.counterparties.documents.show', $doc))->assertOk();
        $this->actingAs($finance)->delete(route('finance.counterparties.documents.destroy', $doc))->assertForbidden();
        $this->actingAs($finance)->put(route('finance.counterparties.documents.update', $doc), ['type' => 'other'])->assertForbidden();
        $legal = $this->userWith(['agreements.manage'], $this->entity);
        $this->actingAs($legal)->delete(route('finance.counterparties.documents.destroy', $doc))->assertSessionHasNoErrors();
        $this->assertSame(0, CounterpartyDocument::query()->count());

        // A removed (or never filed) copy can be filed again.
        $this->artisan('counterparties:file-agreements')->assertSuccessful();
        $this->assertSame($agreement->id, CounterpartyDocument::query()->sole()->agreement_id);
        $this->artisan('counterparties:file-agreements')->assertSuccessful();
        $this->assertSame(1, CounterpartyDocument::query()->count());

        // The agreement's own reminder covers the filed copy.
        Notification::fake();
        CounterpartyDocument::query()->update(['expires_on' => now()->addDays(5)->toDateString()]);
        $this->artisan('counterparties:document-reminders')->expectsOutputToContain('0 documents');
    }

    public function test_a_form_only_we_sign_goes_to_our_signer_alone(): void
    {
        $agreement = $this->draft(['template_id' => null, 'document' => UploadedFile::fake()->createWithContent('form.pdf', '%PDF-1.4 bank form'), 'signers' => [
            ['role' => 'company', 'person_id' => $this->director->id, 'name' => 'x', 'email' => 'dan@example.com'],
        ]]);

        $this->actingAs($this->owner)->post(route('people.agreements.send', $agreement))->assertSessionHasNoErrors();
        $this->signAs('dan@example.com')->assertSessionHasNoErrors();

        $this->assertSame('signed', $agreement->fresh()->status->value);
        $this->assertSame($agreement->id, CounterpartyDocument::query()->where('type', 'service_agreement')->sole()->agreement_id);
    }

    public function test_a_contract_we_wrote_still_needs_their_signature(): void
    {
        $agreement = $this->draft(['signers' => [
            ['role' => 'company', 'person_id' => $this->director->id, 'name' => 'x', 'email' => 'dan@example.com'],
        ]]);

        $this->actingAs($this->owner)->post(route('people.agreements.send', $agreement))->assertSessionHasErrors('signers');
        $this->assertSame('draft', $agreement->fresh()->status->value);
    }

    public function test_their_side_already_signed_the_upload_and_ours_signs_in_onse(): void
    {
        $agreement = $this->draft(['template_id' => null, 'document' => UploadedFile::fake()->createWithContent('signed-by-acme.pdf', '%PDF-1.4 signed by Acme'), 'signers' => [
            // No email needed: they are never asked.
            ['role' => 'counterparty', 'name' => 'Clara Contact', 'email' => '', 'signed_outside' => true],
            ['role' => 'company', 'person_id' => $this->director->id, 'name' => 'x', 'email' => 'dan@example.com'],
        ]]);
        $this->assertNull($agreement->signers()->where('role', 'counterparty')->sole()->email);

        $this->actingAs($this->owner)->post(route('people.agreements.send', $agreement))->assertSessionHasNoErrors();
        $agreement->refresh();
        $this->assertSame('partially_signed', $agreement->status->value);
        $clara = $agreement->signers()->where('role', 'counterparty')->sole();
        $this->assertSame(['signed', 'outside'], [$clara->status, $clara->signature_type]);
        $this->assertSame(1, $agreement->events()->where('event', 'signed_outside')->count());
        // Only our director is invited, even though Clara comes first.
        Notification::assertSentTimes(SignatureRequested::class, 1);

        $this->signAs('dan@example.com')->assertSessionHasNoErrors();
        $this->assertSame('signed', $agreement->fresh()->status->value);
        // The certificate says Clara signed the file before it was sent.
        $this->assertStringContainsString('before it was sent', view('agreements.certificate', [
            'agreement' => $agreement->fresh(), 'signers' => $agreement->signers()->get(), 'certificate' => true,
        ])->render());
    }

    public function test_signatures_made_elsewhere_need_an_uploaded_pdf_and_someone_left_to_sign(): void
    {
        $outside = ['role' => 'counterparty', 'name' => 'Clara Contact', 'email' => '', 'signed_outside' => true];

        // A text generated in Onse can't have been signed before.
        $this->actingAs($this->owner)->post(route('people.agreements.store'), $this->payload(['signers' => [$outside]]))
            ->assertSessionHasErrors('signers.0.signed_outside');
        // Not marked as signed elsewhere, they need an email for the link.
        $this->actingAs($this->owner)->post(route('people.agreements.store'), $this->payload(['template_id' => null, 'document' => UploadedFile::fake()->createWithContent('f.pdf', '%PDF-1.4'), 'signers' => [[...$outside, 'signed_outside' => false]]]))
            ->assertSessionHasErrors('signers.0.email');

        // Everyone signed already: that's "Already signed", not sending.
        $agreement = $this->draft(['template_id' => null, 'document' => UploadedFile::fake()->createWithContent('f.pdf', '%PDF-1.4'), 'signers' => [$outside]]);
        $this->actingAs($this->owner)->post(route('people.agreements.send', $agreement))->assertSessionHasErrors('signers');
        $this->assertSame('draft', $agreement->fresh()->status->value);
    }

    public function test_the_sender_stays_on_the_page_when_others_were_asked_too(): void
    {
        $agreement = $this->draft(['template_id' => null, 'sequential' => false, 'document' => UploadedFile::fake()->createWithContent('f.pdf', '%PDF-1.4'), 'signers' => [
            ['role' => 'counterparty', 'name' => 'Clara Contact', 'email' => 'clara@acme.test'],
            ['role' => 'company', 'person_id' => null, 'name' => 'x', 'email' => $this->owner->email],
        ]]);

        $response = $this->actingAs($this->owner)->from(route('people.agreements.show', $agreement))->post(route('people.agreements.send', $agreement));
        $response->assertRedirect(route('people.agreements.show', $agreement));
        // They sign from the page instead.
        $this->actingAs($this->owner)->get(route('people.agreements.show', $agreement))
            ->assertInertia(fn (Assert $page) => $page->where('agreement.signers.1.isMe', true));
        $this->assertStringContainsString('/sign/', (string) $this->actingAs($this->owner)->post(route('people.agreements.sign-now', $agreement))->headers->get('Location'));
    }

    public function test_a_signer_who_is_signed_in_signs_now_without_a_code(): void
    {
        // The owner signs for the company as a user, with no person record.
        $agreement = $this->draft(['template_id' => null, 'document' => UploadedFile::fake()->createWithContent('form.pdf', '%PDF-1.4 bank form'), 'signers' => [
            ['role' => 'company', 'person_id' => null, 'name' => 'x', 'email' => $this->owner->email],
        ]]);
        $this->assertSame($this->owner->id, $agreement->signers()->sole()->user_id);

        // Sending takes the sender straight to their signature.
        $response = $this->actingAs($this->owner)->post(route('people.agreements.send', $agreement));
        $this->assertStringContainsString('/sign/', (string) $response->headers->get('Location'));
        $token = basename((string) $response->headers->get('Location'));

        $this->actingAs($this->owner)->post(route('sign.submit', $token), ['type' => 'drawn', 'image' => self::PNG, 'consent' => '1'])->assertSessionHasNoErrors();
        $this->assertSame('signed', $agreement->fresh()->status->value);

        // Someone else can't take that turn.
        $other = $this->draft(['template_id' => null, 'document' => UploadedFile::fake()->createWithContent('f.pdf', '%PDF-1.4'), 'signers' => [
            ['role' => 'company', 'person_id' => $this->director->id, 'name' => 'x', 'email' => 'dan@example.com'],
        ]]);
        $this->actingAs($this->owner)->post(route('people.agreements.send', $other))->assertRedirect();
        $this->actingAs($this->owner)->post(route('people.agreements.sign-now', $other))->assertRedirect()->assertSessionHas('inertia.flash_data.toast');
        $this->actingAs($this->owner)->get(route('people.agreements.show', $other))
            ->assertInertia(fn (Assert $page) => $page->where('agreement.signers.0.isMe', false));
    }

    public function test_recorded_counterparty_agreement_is_filed_and_cannot_ask_for_confirmation(): void
    {
        $agreement = $this->draft(['template_id' => null, 'document' => UploadedFile::fake()->createWithContent('signed.pdf', '%PDF-1.4 signed with Acme')]);

        $this->actingAs($this->owner)->post(route('people.agreements.record', $agreement), ['signed_on' => '2026-01-15', 'ask_person' => true])
            ->assertSessionHasErrors('ask_person');
        $this->assertSame('draft', $agreement->fresh()->status->value);

        $this->actingAs($this->owner)->post(route('people.agreements.record', $agreement), ['signed_on' => '2026-01-15', 'ask_person' => false])
            ->assertSessionHasNoErrors();
        $this->assertSame('signed', $agreement->fresh()->status->value);
        Notification::assertNotSentTo(new AnonymousNotifiable, SignatureRequested::class);

        // The uploaded contract, plus its signature certificate.
        $this->assertSame(['service_agreement', 'other'], CounterpartyDocument::query()->orderBy('id')->pluck('type')->all());
        $doc = CounterpartyDocument::query()->where('type', 'service_agreement')->sole();
        $this->assertSame($agreement->id, $doc->agreement_id);
        $this->assertSame($this->owner->id, $doc->uploaded_by_id);
        $this->assertSame('2026-01-15', $doc->issued_on?->toDateString());
        // The contract is the uploaded PDF itself.
        $this->assertSame('%PDF-1.4 signed with Acme', app(CounterpartyDocuments::class)->contents($doc));
    }

    public function test_validation_of_the_party(): void
    {
        $person = Person::factory()->create(['email' => 'p@example.com']);
        $store = fn (array $overrides) => $this->actingAs($this->owner)->post(route('people.agreements.store'), $this->payload($overrides));

        $store(['person_id' => $person->id])->assertSessionHasErrors('person_id');
        $store(['counterparty_id' => null])->assertSessionHasErrors(['person_id', 'counterparty_id']);

        $archived = Counterparty::query()->create(['name' => 'Old Co', 'kind' => 'vendor']);
        $archived->forceFill(['archived_at' => now()])->save();
        $store(['counterparty_id' => $archived->id])->assertSessionHasErrors('counterparty_id');

        $engagement = Engagement::query()->create(['person_id' => $person->id, 'entity_id' => $this->entity->id, 'type' => 'contractor', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $store(['engagement_id' => $engagement->id])->assertSessionHasErrors('engagement_id');

        // The other side signs for the counterparty, not as "the person".
        $store(['signers' => [['role' => 'employee', 'name' => 'x', 'email' => 'p@example.com']]])->assertSessionHasErrors('signers.0.role');
        // And a person agreement has no counterparty signer.
        $store(['counterparty_id' => null, 'person_id' => $person->id, 'template_id' => null, 'body_html' => '<p>x</p>', 'signers' => [['role' => 'counterparty', 'name' => 'x', 'email' => 'x@example.com']]])
            ->assertSessionHasErrors('signers.0.role');

        $this->assertSame(0, Agreement::query()->count());
    }

    public function test_access_follows_agreements_manage_in_the_entity(): void
    {
        $agreement = $this->draft();
        $other = Entity::factory()->create();
        $outsider = $this->userWith(['agreements.manage'], $other);

        $this->actingAs($outsider)->post(route('people.agreements.store'), $this->payload())->assertForbidden();
        $this->actingAs($outsider)->get(route('people.agreements.show', $agreement))->assertForbidden();
        $this->actingAs($outsider)->post(route('people.agreements.send', $agreement))->assertForbidden();
        $this->actingAs($outsider)->get(route('people.agreements.download', $agreement))->assertForbidden();

        // Agreement managers of our entity handle it without any people rights.
        $manager = $this->userWith(['agreements.manage'], $this->entity);
        $this->actingAs($manager)->get(route('people.agreements.show', $agreement))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('agreement.person', null)->where('agreement.counterparty.name', 'Acme GmbH'));
        $this->actingAs($manager)->get(route('people.agreements.create', ['counterparty' => $this->acme->id]))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('counterparty.id', $this->acme->id)->where('counterparty.email', 'legal@acme.test'));
        $this->draft(['title' => 'Second'], $manager);

        // The counterparty page lists agreements of entities where the viewer manages them only.
        $this->actingAs($this->owner)->post(route('people.agreements.store'), $this->payload(['entity_id' => $other->id, 'title' => 'Elsewhere', 'signers' => []]))->assertSessionHasNoErrors();
        $this->actingAs($manager)->get(route('finance.counterparties.show', $this->acme))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('agreements', 2)->where('canCreateAgreement', true)
                ->where('agreements', fn ($list) => collect($list)->pluck('title')->sort()->values()->all() === ['Second', 'Services agreement — Acme']));
        $this->actingAs($outsider)->get(route('finance.counterparties.show', $this->acme))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('agreements', 1)->where('agreements.0.title', 'Elsewhere'));
        $finance = $this->userWith(['finance.view'], $this->entity);
        $this->actingAs($finance)->get(route('finance.counterparties.show', $this->acme))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('agreements', 0)->where('canCreateAgreement', false));
    }

    public function test_renderer_fields_follow_the_party(): void
    {
        $renderer = app(AgreementRenderer::class);
        $person = Person::factory()->create(['legal_name' => 'Jane Person', 'email' => 'jane@example.com', 'tax_id' => 'PT999']);

        $withAcme = $this->draft();
        $values = $renderer->values($withAcme);
        $this->assertSame('Acme GmbH', $values['counterparty.name']);
        $this->assertSame('DE123456789', $values['counterparty.tax_id']);
        $this->assertSame('Hauptstr. 1, Berlin', $values['counterparty.address']);
        $this->assertSame('Germany', $values['counterparty.country']);
        $this->assertSame('legal@acme.test', $values['counterparty.email']);
        $this->assertNull($values['person.legal_name']);
        $this->assertNull($values['person.tax_id']);
        $this->assertNull($values['payout.iban']);
        $this->assertNull($values['engagement.title']);
        // A person field in a counterparty contract stays a visible blank, never someone's data.
        $this->assertSame('<p>{{person.legal_name}} / Acme GmbH</p>', $renderer->render('<p>{{person.legal_name}} / {{counterparty.name}}</p>', $withAcme));
        $this->assertContains('counterparty.tax_id', AgreementRenderer::FIELDS);

        $withPerson = Agreement::query()->create(['entity_id' => $this->entity->id, 'person_id' => $person->id, 'type' => 'nda', 'title' => 'NDA']);
        $values = $renderer->values($withPerson);
        $this->assertSame('Jane Person', $values['person.legal_name']);
        $this->assertNull($values['counterparty.name']);
        $this->assertNull($values['counterparty.tax_id']);
    }

    public function test_pages_and_tools_cope_with_agreements_without_a_person(): void
    {
        $agreement = $this->draft();
        $this->post(route('people.agreements.send', $agreement))->assertSessionHasNoErrors();

        $this->actingAs($this->owner)->get(route('people.agreements.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('agreements.data.0.person', null)->where('agreements.data.0.counterparty.name', 'Acme GmbH'));
        $this->actingAs($this->owner)->get(route('people.agreements.show', $agreement))->assertOk();
        $this->actingAs($this->owner)->get(route('people.agreements.download', $agreement))->assertOk();

        OnseServer::actingAs($this->owner)->tool(PendingSignaturesTool::class, [])
            ->assertOk()->assertSee('Acme GmbH')->assertSee('Clara Contact');

        // Someone's portal is unaffected: a counterparty contract is nobody's own.
        $jane = User::factory()->create(['email' => 'jane@example.com']);
        Person::factory()->create(['email' => 'jane@example.com', 'user_id' => $jane->id]);
        $this->actingAs($jane)->get(route('portal'))->assertOk()->assertInertia(fn (Assert $p) => $p->has('toSign', 0));
        $this->actingAs($jane)->get(route('people.agreements.show', $agreement))->assertForbidden();
        $this->actingAs($jane)->get(route('people.agreements.download', $agreement))->assertForbidden();
    }

    public function test_postgres_refuses_an_agreement_with_both_or_neither_party(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('CHECK constraint is Postgres-only.');
        }
        $person = Person::factory()->create();
        $row = ['entity_id' => $this->entity->id, 'type' => 'nda', 'title' => 'x', 'status' => 'draft', 'created_at' => now(), 'updated_at' => now()];

        foreach ([['person_id' => null, 'counterparty_id' => null], ['person_id' => $person->id, 'counterparty_id' => $this->acme->id]] as $party) {
            try {
                DB::transaction(fn () => DB::table('agreements')->insert([...$row, ...$party]));
                $this->fail('the CHECK should refuse it');
            } catch (QueryException $e) {
                $this->assertStringContainsString('agreements_one_party', $e->getMessage());
            }
        }
    }

    public function test_creating_in_another_company_is_refused_before_signers_are_checked(): void
    {
        // A manager of another company learns nothing about who may sign here.
        $other = Entity::factory()->create();
        $manager = $this->userWith(['agreements.manage', 'people.view'], $other);

        foreach ([$this->owner->email, 'nobody@example.com'] as $email) {
            $this->actingAs($manager)->post(route('people.agreements.store'), $this->payload([
                'signers' => [['role' => 'company', 'name' => 'x', 'email' => $email]],
            ]))->assertForbidden()->assertSessionDoesntHaveErrors();
        }
        $this->assertSame(0, Agreement::query()->count());
    }
}
