<?php

namespace Tests\Feature\People;

use App\Enums\SystemRole;
use App\Models\Agreement;
use App\Models\AgreementTemplate;
use App\Models\Compensation;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\EntityOfficer;
use App\Models\Person;
use App\Models\User;
use App\Notifications\SignatureRequested;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Support\SessionKey;
use Tests\Feature\Finance\LedgerTestCase;

/** Regressions from the people / agreements QA pass. */
class AgreementQaRegressionTest extends LedgerTestCase
{
    private Entity $entity;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.documents' => 'local']);
        Notification::fake();
        $this->entity = $this->entity('OPS');
    }

    /** @param array<string, mixed> $extra */
    private function engagement(Person $p, array $extra = [], ?Entity $entity = null): Engagement
    {
        return Engagement::query()->create(['person_id' => $p->id, 'entity_id' => ($entity ?? $this->entity)->id, 'type' => 'employment', 'title' => 'Engineer', 'start_date' => '2026-01-01', ...$extra]);
    }

    /** @param array<string, mixed> $extra */
    private function store(User $as, Person $p, Engagement $e, ?Compensation $c, string $body, array $extra = []): Agreement
    {
        $t = AgreementTemplate::query()->create(['name' => 'Emp', 'type' => 'employment_contract', 'body' => $body]);
        $this->actingAs($as)->post(route('people.agreements.store'), [
            'entity_id' => $this->entity->id, 'person_id' => $p->id, 'engagement_id' => $e->id, 'compensation_id' => $c?->id, 'template_id' => $t->id,
            'type' => 'employment_contract', 'title' => 'Contract', 'auto_renew' => false, 'sequential' => true, ...$extra,
        ])->assertSessionHasNoErrors();

        return Agreement::query()->latest('id')->firstOrFail();
    }

    public function test_pay_and_tax_id_filled_by_the_owner_are_masked_for_hr_without_rights(): void
    {
        $p = Person::factory()->create(['legal_name' => 'Jane', 'email' => 'jane@example.com', 'tax_id' => 'TAX-SECRET-42']);
        $e = $this->engagement($p);
        $c = $e->compensations()->create(['amount' => '4500', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        $agreement = $this->store($this->owner(), $p, $e, $c, '<p>{{person.tax_id}} paid {{compensation.amount}} {{compensation.currency}}</p>');
        $original = (string) $agreement->body_html;
        $this->assertStringContainsString('4 500.00', $original);

        $hr = $this->userWithRole(SystemRole::Hr, $this->entity);
        $this->assertFalse($hr->can('compensation.view', $this->entity));

        $this->actingAs($hr)->get(route('people.agreements.edit', $agreement))->assertOk()
            ->assertInertia(fn ($page) => $page->where('agreement.bodyLocked', true)
                ->where('agreement.bodyHtml', fn ($html) => ! str_contains((string) $html, '4 500.00') && str_contains((string) $html, '{{compensation.amount}}')));
        $preview = $this->actingAs($hr)->get(route('people.agreements.preview', $agreement))->assertOk()->getContent();
        $this->assertStringNotContainsString('4 500.00', (string) $preview);

        // Saving the draft keeps the stored text (the masked one is not written back).
        $this->actingAs($hr)->put(route('people.agreements.update', $agreement), [
            'entity_id' => $this->entity->id, 'person_id' => $p->id, 'engagement_id' => $e->id, 'compensation_id' => null,
            'type' => 'employment_contract', 'title' => 'Contract v2', 'auto_renew' => false, 'sequential' => true,
            'body_html' => '<p>{{person.tax_id}} paid {{compensation.amount}} EUR</p>',
        ])->assertSessionHasNoErrors();
        $agreement->refresh();
        $this->assertSame('Contract v2', $agreement->title);
        $this->assertSame($original, $agreement->body_html);

        // The owner still sees the filled text.
        $this->actingAs($this->owner())->get(route('people.agreements.edit', $agreement))
            ->assertInertia(fn ($page) => $page->where('agreement.bodyLocked', false)->where('agreement.bodyHtml', $original));

        // Once sent, HR cannot download the generated PDF either.
        $this->actingAs($this->owner())->post(route('people.agreements.send', $agreement))->assertSessionHasNoErrors();
        $this->actingAs($hr)->get(route('people.agreements.download', $agreement))->assertForbidden();
        $this->actingAs($this->owner())->get(route('people.agreements.download', $agreement))->assertOk();
    }

    public function test_documents_with_unfilled_fields_cannot_be_sent(): void
    {
        $p = Person::factory()->create(['legal_name' => 'Jane', 'email' => 'jane@example.com']);
        $e = $this->engagement($p);
        $e->compensations()->create(['amount' => '4500', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);

        // No pay chosen: the pay fields stay visible instead of rendering blank.
        $agreement = $this->store($this->owner(), $p, $e, null, '<p>Salary {{compensation.amount}} {{compensation.currency}} for {{person.legal_name}}</p>');
        $this->assertStringContainsString('{{compensation.amount}}', (string) $agreement->body_html);
        $this->assertStringContainsString('Jane', (string) $agreement->body_html);

        $this->post(route('people.agreements.send', $agreement))
            ->assertSessionHasErrors(['agreement' => __('Fill in these fields before sending: :fields. Add the missing details (the person\'s profile, the engagement and pay), or replace these placeholders with text.', ['fields' => 'compensation.amount, compensation.currency'])]);
        $this->assertSame('draft', $agreement->fresh()->status->value);
        Notification::assertNothingSent();
    }

    public function test_a_field_with_no_value_yet_stays_a_placeholder_until_it_is_filled(): void
    {
        $p = Person::factory()->create(['legal_name' => 'Jane', 'email' => 'jane@example.com', 'citizenship' => 'UA', 'tax_id' => null]);
        $e = $this->engagement($p);

        // Not "registered in Ukraine under number ,": the gap stays visible.
        $agreement = $this->store($this->owner(), $p, $e, null, '<p>{{person.legal_name}}, registered in {{person.citizenship}} under number {{person.tax_id}}</p>');
        $this->assertStringContainsString('under number {{person.tax_id}}', (string) $agreement->body_html);
        $this->post(route('people.agreements.send', $agreement))->assertSessionHasErrors('agreement');
        $this->assertSame('draft', $agreement->fresh()->status->value);

        // Filled on the profile later: sending fills it in.
        $p->update(['tax_id' => '1234567890']);
        $this->post(route('people.agreements.send', $agreement))->assertSessionHasNoErrors();
        $this->assertStringContainsString('under number 1234567890', (string) $agreement->fresh()->body_html);
    }

    public function test_crypto_pay_is_rendered_at_its_precision(): void
    {
        $p = Person::factory()->create(['legal_name' => 'Jane', 'email' => 'jane@example.com']);
        $e = $this->engagement($p);
        $c = $e->compensations()->create(['amount' => '0.0125', 'currency_code' => 'BTC', 'effective_from' => '2026-01-01', 'payout_method' => 'crypto']);

        $agreement = $this->store($this->owner(), $p, $e, $c, '<p>Fee {{compensation.amount}} {{compensation.currency}}</p>');

        $this->assertStringContainsString('Fee 0.0125 BTC', (string) $agreement->body_html);
    }

    public function test_reminding_a_signer_who_is_not_up_yet_sends_nothing(): void
    {
        $p = Person::factory()->create(['legal_name' => 'Jane', 'email' => 'jane@example.com']);
        $director = Person::factory()->create(['legal_name' => 'Dan', 'email' => 'dan@example.com']);
        EntityOfficer::query()->create(['entity_id' => $this->entity->id, 'person_id' => $director->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2020-01-01']);
        $agreement = $this->store($this->owner(), $p, $this->engagement($p), null, '<p>NDA for {{person.legal_name}}</p>', ['signers' => [
            ['role' => 'employee', 'person_id' => $p->id, 'name' => 'Jane', 'email' => 'jane@example.com'],
            ['role' => 'company', 'person_id' => $director->id, 'name' => 'Dan', 'email' => 'dan@example.com'],
        ]]);
        $this->post(route('people.agreements.send', $agreement))->assertSessionHasNoErrors();
        $company = $agreement->signers()->where('role', 'company')->sole();

        $this->post(route('people.agreements.remind', [$agreement, $company]))->assertSessionHasNoErrors();

        $this->assertSame('info', session(SessionKey::FLASH_DATA)['toast']['type'] ?? null);
        Notification::assertSentTimes(SignatureRequested::class, 1);
    }

    public function test_own_hr_notes_and_drafts_are_hidden_from_a_manager_who_is_also_an_employee(): void
    {
        $user = $this->userWithRole(SystemRole::Manager, $this->entity);
        $p = Person::factory()->create(['user_id' => $user->id, 'email' => 'me@example.com']);
        $e = $this->engagement($p, ['notes' => 'performance plan']);
        $e->compensations()->create(['amount' => '1000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01', 'notes' => 'below band']);
        $this->store($this->owner(), $p, $e, null, '<p>Termination for {{person.legal_name}}</p>');

        $this->actingAs($user)->get(route('portal'))->assertInertia(fn ($page) => $page
            ->where('engagements.0.notes', null)
            ->where('engagements.0.compensations.0.notes', null)
            ->where('agreements', []));

        // With people.manage in the entity (HR), your own record is like any other.
        $hr = $this->userWithRole(SystemRole::Hr, $this->entity);
        $p->forceFill(['user_id' => $hr->id])->save();
        $this->actingAs($hr)->get(route('portal'))->assertInertia(fn ($page) => $page
            ->where('engagements.0.notes', 'performance plan')
            ->has('agreements', 1));
    }

    public function test_manager_must_be_someone_you_can_see(): void
    {
        $other = $this->entity('OTH');
        $stranger = Person::factory()->create();
        $this->engagement($stranger, entity: $other);
        $colleague = Person::factory()->create();
        $this->engagement($colleague);
        $p = Person::factory()->create();
        $e = $this->engagement($p);
        $hr = $this->userWithRole(SystemRole::Hr, $this->entity);
        $data = ['entity_id' => $this->entity->id, 'type' => 'employment', 'title' => 'Engineer', 'start_date' => '2026-01-01', 'status' => 'active', 'fte' => '1'];

        $this->actingAs($hr)->put(route('engagements.update', $e), [...$data, 'manager_person_id' => $stranger->id])->assertSessionHasErrors('manager_person_id');
        $this->actingAs($hr)->put(route('engagements.update', $e), [...$data, 'manager_person_id' => $colleague->id])->assertSessionHasNoErrors();
        $this->assertSame($colleague->id, $e->fresh()->manager_person_id);
    }
}
