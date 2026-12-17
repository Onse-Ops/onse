<?php

namespace Tests\Feature\People;

use App\Models\Agreement;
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
use Tests\TestCase;

/** Agreements signed before Onse: recorded from the uploaded copy, optionally confirmed by the person. */
class RecordSignedAgreementTest extends TestCase
{
    use RefreshDatabase;

    private Entity $entity;

    private Person $employee;

    private Person $director;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.documents' => 'local']);
        Notification::fake();

        $this->owner = $this->owner();
        $this->entity = Entity::factory()->create(['legal_name' => 'Onse Holding Ltd']);
        $this->employee = Person::factory()->create(['legal_name' => 'Jane Employee', 'email' => 'jane@example.com']);
        $this->director = Person::factory()->create(['legal_name' => 'Dan Director', 'email' => 'dan@example.com']);
        EntityOfficer::query()->create(['entity_id' => $this->entity->id, 'person_id' => $this->director->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2020-01-01']);
        $this->employee->engagements()->create(['entity_id' => $this->entity->id, 'type' => 'contractor', 'title' => 'Consultant', 'start_date' => '2025-03-01']);
    }

    private function uploadedDraft(): Agreement
    {
        $this->actingAs($this->owner)->post(route('people.agreements.store'), [
            'entity_id' => $this->entity->id, 'person_id' => $this->employee->id,
            'type' => 'service_agreement', 'title' => 'Consulting agreement — Jane', 'auto_renew' => false, 'sequential' => true,
            'document' => UploadedFile::fake()->createWithContent('signed.pdf', '%PDF-1.4 signed on paper'),
            'signers' => [
                ['role' => 'employee', 'person_id' => $this->employee->id, 'name' => 'x', 'email' => 'x@example.com'],
                ['role' => 'company', 'person_id' => $this->director->id, 'name' => 'x', 'email' => 'dan@example.com'],
            ],
        ])->assertSessionHasNoErrors();

        return Agreement::query()->latest('id')->firstOrFail();
    }

    public function test_recorded_without_confirmation_is_signed_on_that_date_without_mails(): void
    {
        $agreement = $this->uploadedDraft();

        $this->actingAs($this->owner)->post(route('people.agreements.record', $agreement), ['signed_on' => '2025-03-12', 'ask_person' => false])
            ->assertSessionHasNoErrors();

        $agreement->refresh();
        $this->assertSame('signed', $agreement->status->value);
        $this->assertSame('2025-03-12', $agreement->signed_on?->toDateString());
        $this->assertSame('2025-03-12', $agreement->effective_date?->toDateString(), 'in force from the signing date');
        $this->assertSame($this->owner->id, $agreement->recorded_by);
        $this->assertSame(['outside', 'outside'], $agreement->signers()->orderBy('position')->pluck('signature_type')->all());
        $this->assertSame('2025-03-12', $agreement->signers()->first()?->signed_at?->toDateString());

        // The certificate says how it was signed, never as an e-signature.
        $this->assertNotNull($agreement->signed_path);
        Notification::assertNothingSent();
        $this->assertSame(['recorded', 'signed_outside', 'signed_outside', 'completed'], SignatureEvent::query()->orderBy('id')->pluck('event')->all());

        $this->actingAs($this->owner)->get(route('people.agreements.show', $agreement))
            ->assertInertia(fn ($p) => $p->where('agreement.signedOn', '2025-03-12')->where('agreement.statusLabel', 'Signed')->where('agreement.signers.0.signatureType', 'outside'));
    }

    public function test_the_person_confirms_with_a_code_and_cannot_sign_instead(): void
    {
        $agreement = $this->uploadedDraft();

        $this->actingAs($this->owner)->post(route('people.agreements.record', $agreement), ['signed_on' => '2025-03-12', 'ask_person' => true])
            ->assertSessionHasNoErrors();

        $agreement->refresh();
        $this->assertSame('sent', $agreement->status->value);
        $this->assertSame('outside', $agreement->signers()->where('role', 'company')->sole()->signature_type);
        $this->actingAs($this->owner)->get(route('people.agreements.show', $agreement))
            ->assertInertia(fn ($p) => $p->where('agreement.statusLabel', 'Awaiting confirmation'));

        // Only the person is asked, and the mail asks to confirm, not to sign.
        $token = null;
        Notification::assertSentTo(new AnonymousNotifiable, SignatureRequested::class, function (SignatureRequested $n, $channels, $notifiable) use (&$token) {
            $this->assertSame(['jane@example.com'], array_keys((array) $notifiable->routes['mail']));
            $this->assertStringStartsWith('Please confirm:', (string) $n->toMail($notifiable)->subject);
            $token = basename($n->url);

            return true;
        });
        Notification::assertSentTimes(SignatureRequested::class, 1);

        auth()->logout();
        $this->get(route('sign.show', $token))->assertInertia(fn ($p) => $p->where('agreement.signedOn', '2025-03-12')->where('active', true));
        $this->post(route('sign.code', $token))->assertSessionHasNoErrors();
        $code = null;
        Notification::assertSentTo(new AnonymousNotifiable, SignatureCode::class, function (SignatureCode $n) use (&$code) {
            $code = $n->code;

            return true;
        });

        // A drawn signature is not what is asked here.
        $this->post(route('sign.submit', $token), ['code' => $code, 'type' => 'typed', 'typed_name' => 'Jane', 'consent' => '1'])->assertSessionHasErrors('type');

        $this->post(route('sign.submit', $token), ['code' => $code, 'type' => 'confirm', 'consent' => '1'])
            ->assertSessionHasNoErrors()->assertRedirect(route('sign.finished'));

        $agreement->refresh();
        $this->assertSame('signed', $agreement->status->value);
        $person = $agreement->signers()->where('role', 'employee')->sole();
        $this->assertSame('confirm', $person->signature_type);
        $this->assertNotNull($person->ip);
        $this->assertTrue(SignatureEvent::query()->where('event', 'confirmed')->where('agreement_signer_id', $person->id)->exists());

        // The person and the recorder hear it is done; the director signed on paper and gets nothing.
        Notification::assertSentTo(new AnonymousNotifiable, AgreementUpdated::class, fn ($n, $c, $notifiable) => array_keys((array) $notifiable->routes['mail']) === ['jane@example.com']);
        Notification::assertSentTo($this->owner, AgreementUpdated::class);
        Notification::assertSentTimes(AgreementUpdated::class, 2);
    }

    public function test_the_person_can_say_it_is_not_their_agreement(): void
    {
        $agreement = $this->uploadedDraft();
        $this->actingAs($this->owner)->post(route('people.agreements.record', $agreement), ['signed_on' => '2025-03-12', 'ask_person' => true]);
        $token = null;
        Notification::assertSentTo(new AnonymousNotifiable, SignatureRequested::class, function (SignatureRequested $n) use (&$token) {
            $token = basename($n->url);

            return true;
        });

        auth()->logout();
        $this->post(route('sign.decline', $token), ['reason' => 'Page 3 is different'])->assertRedirect(route('sign.finished'));

        $this->assertSame('declined', $agreement->fresh()?->status->value);
        Notification::assertSentTo($this->owner, AgreementUpdated::class);
    }

    public function test_only_uploaded_drafts_with_a_past_date_can_be_recorded(): void
    {
        $agreement = $this->uploadedDraft();

        $this->actingAs($this->owner)->post(route('people.agreements.record', $agreement), ['signed_on' => now()->addDay()->toDateString(), 'ask_person' => false])
            ->assertSessionHasErrors('signed_on');

        // A generated text was never signed on paper.
        $generated = $agreement->replicate(['document_path', 'document_sha256']);
        $generated->body_html = '<p>Text</p>';
        $generated->save();
        $this->actingAs($this->owner)->post(route('people.agreements.record', $generated), ['signed_on' => '2025-03-12', 'ask_person' => false])
            ->assertSessionHasErrors('document');

        $this->actingAs($this->owner)->post(route('people.agreements.record', $agreement), ['signed_on' => '2025-03-12', 'ask_person' => false])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->post(route('people.agreements.record', $agreement), ['signed_on' => '2025-03-12', 'ask_person' => false])
            ->assertSessionHasErrors('agreement');

        $someone = User::factory()->create();
        $this->actingAs($someone)->post(route('people.agreements.record', $generated), ['signed_on' => '2025-03-12', 'ask_person' => false])->assertForbidden();
    }
}
