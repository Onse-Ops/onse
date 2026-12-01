<?php

namespace Tests\Feature\People;

use App\Enums\SystemRole;
use App\Models\Agreement;
use App\Models\AgreementSigner;
use App\Models\AgreementTemplate;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\EntityOfficer;
use App\Models\Person;
use App\Models\SignatureEvent;
use App\Models\User;
use App\Notifications\AgreementUpdated;
use App\Notifications\SignatureCode;
use App\Notifications\SignatureRequested;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SigningTest extends TestCase
{
    use RefreshDatabase;

    private Entity $entity;

    private Person $employee;

    private Person $director;

    private const PNG = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.documents' => 'local']);
        Notification::fake();

        $this->entity = Entity::factory()->create(['legal_name' => 'Onse Holding Ltd']);
        $this->employee = Person::factory()->create(['legal_name' => 'Jane Employee', 'email' => 'jane@example.com']);
        $this->director = Person::factory()->create(['legal_name' => 'Dan Director', 'email' => 'dan@example.com']);
        EntityOfficer::query()->create(['entity_id' => $this->entity->id, 'person_id' => $this->director->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2020-01-01']);
        $engagement = Engagement::query()->create(['person_id' => $this->employee->id, 'entity_id' => $this->entity->id, 'type' => 'employment', 'title' => 'Engineer', 'start_date' => '2026-01-01']);
        $engagement->compensations()->create(['amount' => '4500', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
    }

    private function draft(array $overrides = []): Agreement
    {
        $template = AgreementTemplate::query()->create(['name' => 'Employment', 'type' => 'employment_contract', 'body' => '<h1>Contract</h1><p>{{entity.legal_name}} employs {{person.legal_name}} as {{engagement.title}} for {{compensation.amount}} {{compensation.currency}} {{compensation.period}}. <script>alert(1)</script> {{unknown.field}}</p>']);
        $engagement = $this->employee->engagements()->sole();

        $this->actingAs($this->owner())->post(route('people.agreements.store'), array_merge([
            'entity_id' => $this->entity->id, 'person_id' => $this->employee->id, 'engagement_id' => $engagement->id,
            'compensation_id' => $engagement->compensations()->sole()->id, 'template_id' => $template->id,
            'type' => 'employment_contract', 'title' => 'Employment contract — Jane', 'auto_renew' => false, 'sequential' => true,
            'signers' => [
                ['role' => 'employee', 'person_id' => $this->employee->id, 'name' => 'Jane Employee', 'email' => 'jane@example.com'],
                ['role' => 'company', 'person_id' => $this->director->id, 'name' => 'Dan Director', 'email' => 'dan@example.com'],
            ],
        ], $overrides))->assertSessionHasNoErrors();

        return Agreement::query()->latest('id')->firstOrFail();
    }

    /** Capture the plain token from the invitation email. */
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

    private function signAs(string $email, array $input = []): TestResponse
    {
        $token = $this->tokenFor($email);
        $this->post(route('sign.code', $token))->assertSessionHasNoErrors();

        return $this->post(route('sign.submit', $token), array_merge(['code' => $this->codeFor($email), 'type' => 'drawn', 'image' => self::PNG, 'consent' => '1'], $input));
    }

    public function test_template_fills_fields_and_escapes_values(): void
    {
        $agreement = $this->draft();

        $this->assertStringContainsString('Onse Holding Ltd employs Jane Employee as Engineer for 4 500.00 EUR', $agreement->body_html);
        $this->assertStringContainsString('{{unknown.field}}', $agreement->body_html, 'unknown fields stay visible');
        $this->assertSame('draft', $agreement->status->value);
        $this->assertCount(2, $agreement->signers);
    }

    public function test_contract_terms_come_from_the_entity_and_fill_fields_from_the_agreement(): void
    {
        $this->entity->update(['country' => 'CY', 'dispute_courts' => 'the courts of Limassol']);
        $template = AgreementTemplate::query()->create(['name' => 'NDA', 'type' => 'nda', 'body' => '<p>Incorporated in {{entity.country}}. Project {{fill.project_name}}. Laws of {{entity.governing_law}}; courts: {{entity.courts}}. Place: {{fill.place}}</p>']);

        $agreement = $this->draft(['template_id' => $template->id, 'type' => 'nda', 'title' => 'NDA', 'engagement_id' => null, 'compensation_id' => null,
            'fields' => ['project_name' => 'Onse <Pay>', 'place' => '', 'Bad-Key' => 'x']]);

        // Governing law defaults to the country of incorporation, by name.
        $this->assertStringContainsString('Incorporated in Cyprus. Project Onse &lt;Pay&gt;. Laws of Cyprus; courts: the courts of Limassol.', $agreement->body_html);
        $this->assertStringContainsString('{{fill.place}}', $agreement->body_html, 'a blank value stays a visible blank');
        $this->assertSame(['project_name' => 'Onse <Pay>'], $agreement->fields);
        $this->assertContains('place', collect($this->actingAs($this->owner())->get(route('people.agreements.create', ['person' => $this->employee->id]))
            ->viewData('page')['props']['templates'])->firstWhere('id', $template->id)['fills']);

        // A blank the template asked for blocks sending.
        $this->actingAs($this->owner())->post(route('people.agreements.send', $agreement))->assertSessionHasErrors('agreement');
        $this->assertSame('draft', $agreement->fresh()->status->value);
    }

    public function test_full_sequential_signing_flow(): void
    {
        $agreement = $this->draft();
        $this->post(route('people.agreements.send', $agreement))->assertSessionHasNoErrors();
        $agreement->refresh();

        $this->assertSame('sent', $agreement->status->value);
        $this->assertNotNull($agreement->document_sha256);
        Notification::assertSentTimes(SignatureRequested::class, 1); // company waits for the employee

        // Employee views and signs.
        auth()->logout();
        $token = $this->tokenFor('jane@example.com');
        $this->get(route('sign.show', $token))->assertInertia(fn ($p) => $p->component('sign/show')->where('active', true)->where('signer.email', 'ja••@example.com'));
        $this->get(route('sign.document', $token))->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->signAs('jane@example.com')->assertSessionHasNoErrors()->assertRedirect(route('sign.finished'));
        // The outcome page works without the (now spent) token.
        $this->get(route('sign.finished'))->assertInertia(fn ($p) => $p->component('sign/show')->where('active', false)->where('signer.status', 'signed'));

        $this->assertSame('partially_signed', $agreement->fresh()->status->value);
        // The link is spent.
        $this->get(route('sign.show', $token))->assertNotFound();

        // Company signs (typed) → completed.
        $this->signAs('dan@example.com', ['type' => 'typed', 'typed_name' => 'Dan Director', 'image' => null])->assertSessionHasNoErrors();
        $agreement->refresh();

        $this->assertSame('signed', $agreement->status->value);
        $this->assertNotNull($agreement->signed_path);
        Storage::disk('local')->assertExists($agreement->signed_path);
        $this->assertSame(hash('sha256', Storage::disk('local')->get($agreement->signed_path)), $agreement->signed_sha256);
        Notification::assertSentTimes(AgreementUpdated::class, 3); // 2 signers + creator

        $events = SignatureEvent::query()->where('agreement_id', $agreement->id)->pluck('event')->all();
        foreach (['sent', 'invited', 'viewed', 'otp_sent', 'signed', 'completed'] as $expected) {
            $this->assertContains($expected, $events);
        }
    }

    public function test_a_signed_in_signer_signs_from_the_portal_without_an_email_code(): void
    {
        $agreement = $this->draft();
        $this->post(route('people.agreements.send', $agreement))->assertSessionHasNoErrors();
        $jane = User::factory()->create(['email' => 'jane@example.com']);
        $this->employee->forceFill(['user_id' => $jane->id])->save();
        $dan = User::factory()->create();
        $this->director->forceFill(['user_id' => $dan->id])->save();

        // Only whose turn it is: Jane, not yet the director.
        $this->actingAs($jane)->get(route('portal'))->assertInertia(fn ($p) => $p->has('toSign', 1)->where('toSign.0.title', 'Employment contract — Jane'));
        $this->actingAs($dan)->get(route('portal'))->assertInertia(fn ($p) => $p->has('toSign', 0));
        $janeSigner = $agreement->signers()->where('position', 1)->sole();
        $this->actingAs($dan)->post(route('portal.sign', $janeSigner))->assertForbidden();

        $response = $this->actingAs($jane)->post(route('portal.sign', $janeSigner));
        $portalToken = basename((string) $response->headers->get('Location'));
        $this->actingAs($jane)->get(route('sign.show', $portalToken))->assertInertia(fn ($p) => $p->where('signedIn', true)->where('active', true));

        $this->actingAs($jane)->post(route('sign.submit', $portalToken), ['type' => 'drawn', 'image' => self::PNG, 'consent' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect(route('sign.finished'));
        $this->assertSame('signed', $janeSigner->fresh()->status);
        $this->assertSame('session', SignatureEvent::query()->where('event', 'signed')->sole()->meta['auth']);
        // Both links are spent.
        $this->get(route('sign.show', $this->tokenFor('jane@example.com')))->assertNotFound();
        $this->get(route('sign.show', $portalToken))->assertNotFound();

        // Without the session (someone else holding a link) the code is still needed.
        auth()->logout();
        $danToken = $this->tokenFor('dan@example.com');
        $this->get(route('sign.show', $danToken))->assertInertia(fn ($p) => $p->where('signedIn', false));
        $this->post(route('sign.submit', $danToken), ['type' => 'typed', 'typed_name' => 'Dan Director', 'consent' => '1'])->assertSessionHasErrors('code');
    }

    public function test_wrong_codes_are_limited_and_expired_codes_refused(): void
    {
        $agreement = $this->draft();
        $this->post(route('people.agreements.send', $agreement));
        auth()->logout();
        $token = $this->tokenFor('jane@example.com');
        $this->post(route('sign.code', $token));

        foreach (range(1, 5) as $i) {
            $this->post(route('sign.submit', $token), ['code' => '000000', 'type' => 'typed', 'typed_name' => 'J', 'consent' => '1'])->assertSessionHasErrors('code');
        }
        // Even the right code no longer works after 5 failures.
        $this->post(route('sign.submit', $token), ['code' => $this->codeFor('jane@example.com'), 'type' => 'typed', 'typed_name' => 'J', 'consent' => '1'])->assertSessionHasErrors('code');

        AgreementSigner::query()->where('email', 'jane@example.com')->update(['otp_attempts' => 0, 'otp_expires_at' => now()->subMinute()]);
        $this->post(route('sign.submit', $token), ['code' => $this->codeFor('jane@example.com'), 'type' => 'typed', 'typed_name' => 'J', 'consent' => '1'])->assertSessionHasErrors('code');
        $this->assertSame('pending', AgreementSigner::query()->where('email', 'jane@example.com')->value('status'));
    }

    public function test_consent_is_required(): void
    {
        $agreement = $this->draft();
        $this->post(route('people.agreements.send', $agreement));
        auth()->logout();

        $this->signAs('jane@example.com', ['consent' => null])->assertSessionHasErrors('consent');
    }

    public function test_a_changed_document_blocks_signing(): void
    {
        $agreement = $this->draft();
        $this->post(route('people.agreements.send', $agreement));
        Storage::disk('local')->put($agreement->fresh()->document_path, 'tampered');
        auth()->logout();

        $this->signAs('jane@example.com')->assertSessionHasErrors('document');
        $this->assertTrue(SignatureEvent::query()->where('event', 'tamper_detected')->exists());
    }

    public function test_decline_and_void(): void
    {
        $agreement = $this->draft();
        $this->post(route('people.agreements.send', $agreement));
        auth()->logout();
        $token = $this->tokenFor('jane@example.com');

        $this->post(route('sign.decline', $token), ['reason' => 'Wrong salary'])->assertSessionHasNoErrors();
        $this->assertSame('declined', $agreement->fresh()->status->value);
        Notification::assertSentTo($agreement->creator, AgreementUpdated::class);

        $other = $this->draft(['title' => 'NDA']);
        $this->post(route('people.agreements.void', $other), ['reason' => 'Replaced'])->assertSessionHasNoErrors();
        $this->assertSame('void', $other->fresh()->status->value);
    }

    public function test_uploaded_pdfs_stay_unchanged_and_get_a_certificate(): void
    {
        $file = UploadedFile::fake()->createWithContent('nda.pdf', '%PDF-1.4 fake pdf content');
        $agreement = $this->draft(['template_id' => null, 'document' => $file, 'type' => 'nda', 'title' => 'NDA', 'signers' => [
            ['role' => 'employee', 'person_id' => $this->employee->id, 'name' => 'Jane Employee', 'email' => 'jane@example.com'],
        ]]);
        $this->assertSame(hash('sha256', '%PDF-1.4 fake pdf content'), $agreement->document_sha256);

        $this->post(route('people.agreements.send', $agreement));
        auth()->logout();
        $this->signAs('jane@example.com')->assertSessionHasNoErrors();

        $agreement->refresh();
        $this->assertSame('signed', $agreement->status->value);
        $this->assertSame('%PDF-1.4 fake pdf content', Storage::disk('local')->get($agreement->document_path));
        Storage::disk('local')->assertExists($agreement->signed_path);
    }

    public function test_company_signers_must_be_allowed_to_sign(): void
    {
        $stranger = Person::factory()->create(['email' => 'stranger@example.com']);
        $template = AgreementTemplate::query()->create(['name' => 'T', 'type' => 'nda', 'body' => '<p>x</p>']);

        $this->actingAs($this->owner())->post(route('people.agreements.store'), [
            'entity_id' => $this->entity->id, 'person_id' => $this->employee->id, 'template_id' => $template->id,
            'type' => 'nda', 'title' => 'NDA', 'auto_renew' => false, 'sequential' => true,
            'signers' => [['role' => 'company', 'person_id' => $stranger->id, 'name' => 'Stranger', 'email' => 'stranger@example.com']],
        ])->assertSessionHasErrors('signers.0.email');
    }

    public function test_access_to_agreements(): void
    {
        $agreement = $this->draft();
        $outsider = $this->userWithRole(SystemRole::Manager, Entity::factory()->create());

        $this->actingAs($outsider)->get(route('people.agreements.show', $agreement))->assertForbidden();
        $this->actingAs($outsider)->get(route('people.agreements.download', $agreement))->assertForbidden();

        // The employee (linked login) can see and download their own agreement.
        $user = User::factory()->create();
        $this->employee->forceFill(['user_id' => $user->id])->save();
        $this->post(route('people.agreements.send', $agreement)); // still as owner? re-auth below
        $this->actingAs($this->owner())->post(route('people.agreements.send', $agreement));
        $this->actingAs($user)->get(route('people.agreements.show', $agreement))->assertOk()->assertInertia(fn ($p) => $p->where('canManage', false)->where('agreement.events', []));
        $this->actingAs($user)->get(route('people.agreements.download', $agreement))->assertOk();

        // Preview is sandboxed by CSP and may be framed by the app only (the
        // proxy's default X-Frame-Options DENY would blank the preview).
        $this->actingAs($this->owner())->get(route('people.agreements.preview', $this->draft(['title' => 'Second'])))
            ->assertHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; img-src data:; frame-ancestors 'self'")
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
    }

    public function test_signature_events_are_append_only(): void
    {
        $agreement = $this->draft();
        $this->post(route('people.agreements.send', $agreement));
        $event = SignatureEvent::query()->first();

        $this->expectException(\LogicException::class);
        $event->update(['event' => 'forged']);
    }

    public function test_reminder_command(): void
    {
        $agreement = $this->draft();
        $this->post(route('people.agreements.send', $agreement));
        AgreementSigner::query()->where('email', 'jane@example.com')->update(['updated_at' => now()->subDays(4)]);

        $this->artisan('agreements:reminders')->assertSuccessful();

        Notification::assertSentTimes(SignatureRequested::class, 2);
    }
}
