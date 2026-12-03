<?php

namespace Tests\Feature\People;

use App\Enums\SystemRole;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\AddEngagementsTool;
use App\Mcp\Tools\DraftAgreementsTool;
use App\Models\Agreement;
use App\Models\AgreementTemplate;
use App\Models\Compensation;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\Person;
use App\Models\User;
use App\People\AgreementRenderer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Finance\LedgerTestCase;

/** Regressions from the second people / agreements review. */
class PeoplePayReview2RegressionTest extends LedgerTestCase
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
    private function engagement(Person $p, array $extra = []): Engagement
    {
        return Engagement::query()->create(['person_id' => $p->id, 'entity_id' => $this->entity->id, 'type' => 'employment', 'title' => 'Engineer', 'start_date' => '2026-01-01', ...$extra]);
    }

    private function store(User $as, Person $p, Engagement $e, ?Compensation $c, string $body): Agreement
    {
        $t = AgreementTemplate::query()->create(['name' => 'Emp', 'type' => 'employment_contract', 'body' => $body]);
        $this->actingAs($as)->post(route('people.agreements.store'), [
            'entity_id' => $this->entity->id, 'person_id' => $p->id, 'engagement_id' => $e->id, 'compensation_id' => $c?->id, 'template_id' => $t->id,
            'type' => 'employment_contract', 'title' => 'Contract', 'auto_renew' => false, 'sequential' => true,
        ])->assertSessionHasNoErrors();

        return Agreement::query()->latest('id')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function form(Agreement $a, array $extra = []): array
    {
        return [
            'entity_id' => $a->entity_id, 'person_id' => $a->person_id, 'engagement_id' => $a->engagement_id, 'compensation_id' => $a->compensation_id,
            'type' => 'employment_contract', 'title' => 'Contract', 'auto_renew' => false, 'sequential' => true, ...$extra,
        ];
    }

    public function test_values_filled_in_stay_masked_after_the_records_change(): void
    {
        $p = Person::factory()->create(['legal_name' => 'Jane', 'email' => 'jane@example.com', 'tax_id' => 'OLD-TAX-1']);
        $e = $this->engagement($p);
        $c = $e->compensations()->create(['amount' => '4500', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        $agreement = $this->store($this->owner(), $p, $e, $c, '<p>{{person.tax_id}} paid {{compensation.amount}}</p>');
        $this->assertStringContainsString('4 500.00', (string) $agreement->body_html);
        // Stored encrypted, never in the model's array / JSON.
        $this->assertArrayNotHasKey('filled_sensitive', $agreement->toArray());
        $this->assertStringNotContainsString('OLD-TAX-1', (string) DB::table('agreements')->where('id', $agreement->id)->value('filled_sensitive'));

        $c->update(['amount' => '4600']);
        $p->update(['tax_id' => 'NEW-TAX-2']);

        $hr = $this->userWithRole(SystemRole::Hr, $this->entity);
        $this->actingAs($hr)->get(route('people.agreements.edit', $agreement))->assertOk()
            ->assertInertia(fn ($page) => $page->where('agreement.bodyLocked', true)
                ->where('agreement.bodyHtml', fn ($html) => ! str_contains((string) $html, '4 500.00') && str_contains((string) $html, '{{compensation.amount}}')));
        $preview = (string) $this->actingAs($hr)->get(route('people.agreements.preview', $agreement))->getContent();
        $this->assertStringNotContainsString('4 500.00', $preview);

        // The old tax id too, for someone without people.manage.
        $renderer = app(AgreementRenderer::class);
        $agreement->refresh();
        $this->assertSame('<p>{{person.tax_id}} paid {{compensation.amount}}</p>', $renderer->mask((string) $agreement->body_html, $agreement, [...AgreementRenderer::SENSITIVE, ...AgreementRenderer::PAY]));
    }

    public function test_bodies_without_recorded_values_are_masked_for_any_past_pay(): void
    {
        $p = Person::factory()->create(['legal_name' => 'Jane', 'email' => 'jane@example.com']);
        $e = $this->engagement($p);
        $e->compensations()->create(['amount' => '4500', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01', 'effective_to' => '2026-05-31']);
        $e->compensations()->create(['amount' => '5200', 'currency_code' => 'EUR', 'effective_from' => '2026-06-01']);
        // Typed by the owner (or from before values were recorded): no link to pay.
        $agreement = Agreement::query()->create(['entity_id' => $this->entity->id, 'person_id' => $p->id, 'engagement_id' => $e->id, 'type' => 'employment_contract', 'title' => 'Old', 'auto_renew' => false, 'sequential' => true]);
        $agreement->forceFill(['body_html' => '<p>Paid 4 500.00 EUR</p>'])->save();

        $hr = $this->userWithRole(SystemRole::Hr, $this->entity);
        $this->actingAs($hr)->get(route('people.agreements.edit', $agreement))
            ->assertInertia(fn ($page) => $page->where('agreement.bodyLocked', true)->where('agreement.bodyHtml', '<p>Paid {{compensation.amount}} EUR</p>'));
    }

    public function test_changing_the_pay_of_a_filled_text_needs_filling_it_again(): void
    {
        $p = Person::factory()->create(['legal_name' => 'Jane', 'email' => 'jane@example.com']);
        $e = $this->engagement($p);
        $c1 = $e->compensations()->create(['amount' => '4500', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01', 'effective_to' => '2026-05-31']);
        $c2 = $e->compensations()->create(['amount' => '5200', 'currency_code' => 'EUR', 'effective_from' => '2026-06-01']);
        $owner = $this->owner();
        $agreement = $this->store($owner, $p, $e, $c1, '<p>paid {{compensation.amount}}</p>');
        $body = (string) $agreement->body_html;

        // The edit form sends the old text back with the new pay: refused.
        $this->actingAs($owner)->put(route('people.agreements.update', $agreement), $this->form($agreement, ['compensation_id' => $c2->id, 'body_html' => $body]))
            ->assertSessionHasErrors('body_html');
        $this->assertSame($c1->id, $agreement->fresh()->compensation_id);

        // Filling it again from the template uses the new pay.
        $this->actingAs($owner)->put(route('people.agreements.update', $agreement), $this->form($agreement, ['compensation_id' => $c2->id, 'template_id' => $agreement->template_id, 'body_html' => null]))
            ->assertSessionHasNoErrors();
        $agreement->refresh();
        $this->assertSame($c2->id, $agreement->compensation_id);
        $this->assertStringContainsString('5 200.00', (string) $agreement->body_html);
        $this->assertStringNotContainsString('4 500.00', (string) $agreement->body_html);

        // Both amounts stay masked for HR.
        $hr = $this->userWithRole(SystemRole::Hr, $this->entity);
        $this->actingAs($hr)->get(route('people.agreements.edit', $agreement))
            ->assertInertia(fn ($page) => $page->where('agreement.bodyLocked', true)->where('agreement.bodyHtml', fn ($html) => ! str_contains((string) $html, '5 200.00')));
    }

    public function test_a_typed_text_showing_the_previous_pay_is_refused_when_the_pay_changes(): void
    {
        $p = Person::factory()->create(['legal_name' => 'Jane', 'email' => 'jane@example.com']);
        $e = $this->engagement($p);
        $c1 = $e->compensations()->create(['amount' => '4500', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01', 'effective_to' => '2026-05-31']);
        $c2 = $e->compensations()->create(['amount' => '5200', 'currency_code' => 'EUR', 'effective_from' => '2026-06-01']);
        $owner = $this->owner();
        $agreement = Agreement::query()->create(['entity_id' => $this->entity->id, 'person_id' => $p->id, 'engagement_id' => $e->id, 'compensation_id' => $c1->id, 'type' => 'employment_contract', 'title' => 'Typed', 'auto_renew' => false, 'sequential' => true]);
        $agreement->forceFill(['body_html' => '<p>Paid 4 500.00 EUR</p>'])->save();

        $this->actingAs($owner)->put(route('people.agreements.update', $agreement), $this->form($agreement, ['compensation_id' => $c2->id, 'body_html' => '<p>Paid 4 500.00 EUR</p>']))
            ->assertSessionHasErrors('body_html');
        $this->actingAs($owner)->put(route('people.agreements.update', $agreement), $this->form($agreement, ['compensation_id' => $c2->id, 'body_html' => '<p>Paid 5 200.00 EUR</p>']))
            ->assertSessionHasNoErrors();
        $this->assertSame($c2->id, $agreement->fresh()->compensation_id);
    }

    public function test_typed_merge_fields_are_filled_in_when_sent(): void
    {
        $owner = $this->owner();
        $p = Person::factory()->create(['legal_name' => 'Jane Roe', 'email' => 'jane@example.com']);
        $this->engagement($p);
        OnseServer::actingAs($owner)->tool(DraftAgreementsTool::class, ['items' => [
            ['entity' => 'OPS', 'person' => 'jane@example.com', 'type' => 'nda', 'title' => 'NDA', 'text' => 'Between OPS and {{person.legal_name}}.'],
        ]])->assertSee('"ok":1');
        $agreement = Agreement::query()->sole();

        $this->actingAs($owner)->post(route('people.agreements.send', $agreement))->assertSessionHasNoErrors();
        $agreement->refresh();
        $this->assertSame('sent', $agreement->status->value);
        $this->assertStringContainsString('Between OPS and Jane Roe.', (string) $agreement->body_html);
    }

    public function test_fields_the_sender_cannot_fill_are_named_with_what_to_do(): void
    {
        $p = Person::factory()->create(['legal_name' => 'Jane', 'email' => 'jane@example.com']);
        $this->engagement($p);
        $agreement = Agreement::query()->create(['entity_id' => $this->entity->id, 'person_id' => $p->id, 'type' => 'nda', 'title' => 'NDA', 'auto_renew' => false, 'sequential' => true]);
        $agreement->forceFill(['body_html' => '<p>{{person.legal_name}} earns {{compensation.amount}}</p>'])->save();
        $agreement->signers()->create(['position' => 1, 'role' => 'employee', 'person_id' => $p->id, 'name' => 'Jane', 'email' => 'jane@example.com']);

        $this->actingAs($this->owner())->post(route('people.agreements.send', $agreement))
            ->assertSessionHasErrors(['agreement' => __('Fill in these fields before sending: :fields. Add the missing details (the person\'s profile, the engagement and pay), or replace these placeholders with text.', ['fields' => 'compensation.amount'])]);
        $agreement->refresh();
        $this->assertSame('draft', $agreement->status->value);
        $this->assertStringContainsString('{{person.legal_name}}', (string) $agreement->body_html, 'a failed send changes nothing');
    }

    public function test_own_hr_notes_are_hidden_from_a_manager(): void
    {
        $user = $this->userWithRole(SystemRole::Manager, $this->entity);
        $p = Person::factory()->create(['user_id' => $user->id, 'notes' => 'HR: flight risk']);
        $this->engagement($p);
        $this->actingAs($user)->get(route('persons.show', $p))->assertOk()
            ->assertInertia(fn ($page) => $page->where('person.notes', null));

        // Someone else's notes stay visible to a manager.
        $other = Person::factory()->create(['notes' => 'Team lead']);
        $this->engagement($other);
        $this->actingAs($user)->get(route('persons.show', $other))
            ->assertInertia(fn ($page) => $page->where('person.notes', 'Team lead'));

        // HR managing the entity sees their own notes.
        $hr = $this->userWithRole(SystemRole::Hr, $this->entity);
        $own = Person::factory()->create(['user_id' => $hr->id, 'notes' => 'Own note']);
        $this->engagement($own);
        $this->actingAs($hr)->get(route('persons.show', $own))
            ->assertInertia(fn ($page) => $page->where('person.notes', 'Own note'));
    }

    public function test_mcp_refuses_ending_an_engagement_without_an_end_date(): void
    {
        $owner = $this->owner();
        OnseServer::actingAs($owner)->tool(AddEngagementsTool::class, ['items' => [
            ['entity' => 'OPS', 'person_name' => 'Ed', 'person_email' => 'ed@example.com', 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01', 'status' => 'ended',
                'pay' => ['amount' => '1000', 'currency' => 'EUR']],
        ]])->assertSee('"failed":1');
        $this->assertSame(0, Engagement::query()->count());
        $this->assertSame(0, Person::query()->where('email', 'ed@example.com')->count());

        // Updating an existing engagement: the merged values count.
        OnseServer::actingAs($owner)->tool(AddEngagementsTool::class, ['items' => [
            ['entity' => 'OPS', 'person_name' => 'Ed', 'person_email' => 'ed@example.com', 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01'],
        ]])->assertSee('"ok":1');
        OnseServer::actingAs($owner)->tool(AddEngagementsTool::class, ['items' => [
            ['entity' => 'OPS', 'person' => 'ed@example.com', 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01', 'status' => 'ended'],
        ]])->assertSee('"failed":1');
        $this->assertSame('active', Engagement::query()->sole()->status->value);

        OnseServer::actingAs($owner)->tool(AddEngagementsTool::class, ['items' => [
            ['entity' => 'OPS', 'person' => 'ed@example.com', 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01', 'end_date' => '2026-06-30'],
        ]])->assertSee('"ok":1');
        OnseServer::actingAs($owner)->tool(AddEngagementsTool::class, ['items' => [
            ['entity' => 'OPS', 'person' => 'ed@example.com', 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01', 'status' => 'ended'],
        ]])->assertSee('"ok":1');
        $this->assertSame('ended', Engagement::query()->sole()->status->value);
    }
}
