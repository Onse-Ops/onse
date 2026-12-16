<?php

namespace Tests\Feature\People;

use App\Models\Agreement;
use App\Models\AgreementTemplate;
use App\Models\Entity;
use App\Models\EntityOfficer;
use App\Models\Person;
use App\People\AgreementRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class AgreementSignersAndFieldsTest extends TestCase
{
    use RefreshDatabase;

    private Entity $entity;

    private Person $consultant;

    private Person $director;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        $this->entity = Entity::factory()->create(['email' => 'legal@acme.test']);
        $this->consultant = Person::factory()->create(['legal_name' => 'Jane Roe', 'preferred_name' => 'Janie', 'email' => 'jane@example.com']);
        $this->consultant->forceFill(['payout_details' => ['crypto_address' => 'TCwiVZDygUuvPCJpKy6srGtSZwY9JC2RwP', 'crypto_network' => 'tron']])->save();
        $this->director = Person::factory()->create(['legal_name' => 'Dan Director', 'email' => 'dan@example.com']);
        EntityOfficer::query()->create(['entity_id' => $this->entity->id, 'person_id' => $this->director->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2020-01-01']);
        $this->consultant->engagements()->create(['entity_id' => $this->entity->id, 'type' => 'contractor', 'title' => 'CTO', 'start_date' => '2026-01-01']);
    }

    public function test_a_template_fills_in_the_company_signatory_and_payout_details(): void
    {
        $template = AgreementTemplate::query()->create(['name' => 'CSA', 'type' => 'service_agreement',
            'body' => '<p>{{signatory.name}}|{{signatory.title}}|{{signatory.email}}|{{entity.email}}|{{payout.crypto_network}}|{{payout.crypto_address}}</p>']);

        $this->actingAs($this->owner())->post(route('people.agreements.store'), [
            'entity_id' => $this->entity->id, 'person_id' => $this->consultant->id, 'template_id' => $template->id,
            'type' => 'service_agreement', 'title' => 'CSA', 'auto_renew' => false, 'sequential' => true,
            'signers' => [
                // Whatever is typed, the person signs by their legal name.
                ['role' => 'employee', 'person_id' => $this->consultant->id, 'name' => 'Janie', 'email' => 'jane@example.com'],
                ['role' => 'company', 'person_id' => $this->director->id, 'name' => 'Dan', 'email' => 'dan@example.com'],
            ],
        ])->assertSessionHasNoErrors();

        $agreement = Agreement::query()->sole();
        $this->assertSame('<p>Dan Director|Director|dan@example.com|legal@acme.test|TRON|TCwiVZDygUuvPCJpKy6srGtSZwY9JC2RwP</p>', $agreement->body_html);
        $this->assertSame(['Jane Roe', 'Dan Director'], $agreement->signers()->orderBy('position')->pluck('name')->all());
    }

    public function test_payout_details_are_withheld_like_other_personal_details(): void
    {
        $agreement = Agreement::query()->create([
            'entity_id' => $this->entity->id, 'person_id' => $this->consultant->id, 'type' => 'service_agreement', 'title' => 'CSA',
            'auto_renew' => false, 'sequential' => true,
        ]);

        $draft = app(AgreementRenderer::class)->render('{{payout.crypto_address}}', $agreement, AgreementRenderer::SENSITIVE);

        $this->assertSame('{{payout.crypto_address}}', $draft);
        $this->assertSame(['payout.crypto_address'], app(AgreementRenderer::class)->unresolved($draft));
    }

    public function test_the_form_offers_officers_and_users_who_may_sign_for_the_company(): void
    {
        $owner = $this->owner();

        $this->actingAs($owner)->get(route('people.agreements.create', ['person' => $this->consultant->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('person.legalName', 'Jane Roe')
                ->where('signatories', fn ($list) => collect($list)->contains(fn ($s) => $s['email'] === 'dan@example.com' && $s['title'] === 'Director' && $s['entityId'] === $this->entity->id)
                    // An owner may sign for any company.
                    && collect($list)->contains(fn ($s) => $s['email'] === $owner->email && $s['entityId'] === $this->entity->id)));
    }
}
