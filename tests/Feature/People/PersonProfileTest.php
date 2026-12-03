<?php

namespace Tests\Feature\People;

use App\Enums\SystemRole;
use App\Models\Agreement;
use App\Models\Entity;
use App\Models\Person;
use App\Models\PersonDocument;
use App\People\AgreementRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PersonProfileTest extends TestCase
{
    use RefreshDatabase;

    private function employee(): array
    {
        $user = $this->userWithRole(SystemRole::Employee);
        $person = Person::factory()->create([
            'legal_name' => 'Anna Koval', 'user_id' => $user->id,
            'phone' => null, 'citizenship' => null, 'date_of_birth' => null, 'tax_id' => null, 'address' => null,
        ]);

        return [$user, $person];
    }

    public function test_the_person_fills_the_wizard_step_by_step(): void
    {
        [$user, $person] = $this->employee();

        $this->actingAs($user)->get(route('portal'))
            ->assertInertia(fn ($p) => $p->where('profile.complete', false)->where('profile.done', 0));
        $this->actingAs($user)->get(route('portal.profile', ['step' => 'tax']))
            ->assertInertia(fn ($p) => $p->component('portal/profile')->where('step', 'tax'));

        $this->actingAs($user)->put(route('portal.profile.update'), [
            'legal_name' => 'Anna Koval', 'date_of_birth' => '1990-05-01', 'phone' => '+380671234567', 'emergency_contact' => 'Mother, +380...',
        ])->assertSessionHasNoErrors();
        // A step only touches the fields it sends.
        $this->actingAs($user)->put(route('portal.profile.update'), [
            'citizenship' => 'ua', 'tax_residency' => 'PT', 'tax_id' => ' 1234567890 ', 'address' => 'Rua 1, Lisboa',
        ])->assertSessionHasNoErrors();

        $person->refresh();
        $this->assertSame('1990-05-01', $person->date_of_birth);
        $this->assertSame('UA', $person->citizenship);
        $this->assertSame('PT', $person->tax_residency);
        $this->assertSame('1234567890', $person->tax_id);
        $this->assertSame('Mother, +380...', $person->emergency_contact);
        $this->assertTrue(Activity::query()->where('event', 'profile_self_updated')->exists());

        $this->actingAs($user)->post(route('portal.profile.complete'))->assertRedirect(route('portal'));
        $this->assertNotNull($person->fresh()->profile_completed_at);
    }

    public function test_the_wizard_cannot_change_email_or_notes(): void
    {
        [$user, $person] = $this->employee();
        $person->update(['email' => 'anna@example.com', 'notes' => 'HR only']);

        $this->actingAs($user)->put(route('portal.profile.update'), ['email' => 'evil@example.com', 'notes' => 'x', 'legal_name' => 'Anna K']);

        $person->refresh();
        $this->assertSame('anna@example.com', $person->email);
        $this->assertSame('HR only', $person->notes);
        $this->assertSame('Anna K', $person->legal_name);
    }

    public function test_documents_are_encrypted_at_rest_and_private(): void
    {
        Storage::fake((string) config('filesystems.documents'));
        [$user, $person] = $this->employee();

        $this->actingAs($user)->post(route('persons.documents.store', $person), [
            'type' => 'passport', 'number' => 'FX123456', 'country' => 'UA', 'expires_on' => now()->addYears(5)->toDateString(),
            'file' => UploadedFile::fake()->createWithContent('passport.pdf', '%PDF-1.4 secret passport'),
        ])->assertSessionHasNoErrors();

        $doc = PersonDocument::query()->sole();
        $stored = Storage::disk((string) config('filesystems.documents'))->get($doc->path);
        $this->assertStringNotContainsString('secret passport', (string) $stored);
        $this->assertStringNotContainsString('FX123456', (string) $doc->getRawOriginal('number'));

        // The person reads their own file back.
        $this->actingAs($user)->get(route('persons.documents.show', $doc))->assertOk()
            ->assertSee('secret passport', false);

        // Another employee may not, nor upload for them.
        $other = $this->userWithRole(SystemRole::Employee);
        $this->actingAs($other)->get(route('persons.documents.show', $doc))->assertForbidden();
        $this->actingAs($other)->post(route('persons.documents.store', $person), [
            'type' => 'passport', 'file' => UploadedFile::fake()->createWithContent('p.pdf', '%PDF-1.4 x'),
        ])->assertForbidden();

        // HR reads it (audited) and verifies it.
        $hr = $this->userWithRole(SystemRole::Hr);
        $this->actingAs($hr)->get(route('persons.documents.show', $doc))->assertOk();
        $this->assertTrue(Activity::query()->where('event', 'document_viewed')->exists());
        $this->actingAs($hr)->post(route('persons.documents.verify', $doc), ['verified' => true]);
        $this->assertNotNull($doc->fresh()->verified_at);

        // The person can no longer remove a verified document; HR can.
        $this->actingAs($user)->delete(route('persons.documents.destroy', $doc))->assertForbidden();
        $this->actingAs($hr)->delete(route('persons.documents.destroy', $doc));
        $this->assertSame(0, PersonDocument::query()->count());
        Storage::disk((string) config('filesystems.documents'))->assertMissing($doc->path);
    }

    public function test_completeness_counts_a_valid_identity_document_and_payout(): void
    {
        Storage::fake((string) config('filesystems.documents'));
        [$user, $person] = $this->employee();
        $person->update(['date_of_birth' => '1990-01-01', 'phone' => '1', 'citizenship' => 'UA', 'tax_residency' => 'UA', 'tax_id' => '1', 'address' => 'Kyiv']);

        $upload = fn (string $expires) => $this->actingAs($user)->post(route('persons.documents.store', $person), [
            'type' => 'national_id', 'expires_on' => $expires,
            'file' => UploadedFile::fake()->image('id.jpg'),
        ])->assertSessionHasNoErrors();

        $upload('2020-01-01');
        $this->actingAs($user)->get(route('portal'))->assertInertia(fn ($p) => $p->where('profile.done', 6));
        $upload(now()->addYear()->toDateString());
        $this->actingAs($user)->put(route('portal.payout'), ['crypto_address' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t', 'crypto_network' => 'tron'])->assertSessionHasNoErrors();
        $this->actingAs($user)->get(route('portal'))->assertInertia(fn ($p) => $p->where('profile.complete', true));
    }

    public function test_hr_sees_documents_and_progress_on_the_person_page(): void
    {
        [, $person] = $this->employee();

        $this->actingAs($this->userWithRole(SystemRole::Hr))->get(route('persons.show', $person))
            ->assertInertia(fn ($p) => $p->has('documents', 0)->where('profile.done', 0));
        $this->actingAs($this->userWithRole(SystemRole::Auditor))->get(route('persons.show', $person))
            ->assertInertia(fn ($p) => $p->where('documents', null)->where('profile', null));
    }

    public function test_agreements_can_merge_the_id_document(): void
    {
        $person = Person::factory()->create(['tax_residency' => 'PT', 'date_of_birth' => '1990-05-01']);
        $person->documents()->create([
            'type' => 'passport', 'number' => 'FX123456', 'country' => 'UA', 'expires_on' => now()->addYears(3)->toDateString(),
            'path' => 'x', 'original_name' => 'p.pdf', 'mime' => 'application/pdf', 'size' => 1,
        ]);
        $entity = Entity::factory()->create();
        $agreement = Agreement::query()->create(['entity_id' => $entity->id, 'person_id' => $person->id, 'type' => 'nda', 'title' => 'NDA', 'auto_renew' => false, 'sequential' => true]);

        $values = app(AgreementRenderer::class)->values($agreement);

        $this->assertStringStartsWith('passport No. FX123456 issued in Ukraine, valid until ', (string) $values['person.id_document']);
        $this->assertSame('Portugal', $values['person.tax_residency']);
        $this->assertSame('1990-05-01', $values['person.date_of_birth']);
    }

    public function test_a_payout_address_must_fit_the_chosen_network(): void
    {
        [$user, $person] = $this->employee();
        $tron = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';
        $eth = '0xA0b86991c6218b36c1d19D4a2e9Eb0cE3606eB48';

        $this->actingAs($user)->put(route('portal.payout'), ['crypto_address' => $tron])->assertSessionHasErrors('crypto_network');
        $this->actingAs($user)->put(route('portal.payout'), ['crypto_address' => $tron, 'crypto_network' => 'bsc'])->assertSessionHasErrors('crypto_network');
        $this->actingAs($user)->put(route('portal.payout'), ['crypto_address' => $tron, 'crypto_network' => 'ethereum'])->assertSessionHasErrors('crypto_address');
        $this->actingAs($user)->put(route('portal.payout'), ['crypto_address' => 'TXyz', 'crypto_network' => 'tron'])->assertSessionHasErrors('crypto_address');

        $this->actingAs($user)->put(route('portal.payout'), ['crypto_address' => " {$eth} ", 'crypto_network' => 'ethereum'])->assertSessionHasNoErrors();
        $this->assertSame(['crypto_address' => strtolower($eth), 'crypto_network' => 'ethereum'], array_intersect_key($person->fresh()->payout_pending, ['crypto_address' => 1, 'crypto_network' => 1]));

        // A bank-only payout needs no network.
        $this->actingAs($user)->put(route('portal.payout'), ['iban' => 'PT50 0002 0123 1234 5678 9015 4', 'crypto_network' => 'tron'])->assertSessionHasNoErrors();
        $this->assertNull($person->fresh()->payout_pending['crypto_network']);
    }
}
