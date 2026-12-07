<?php

namespace Tests\Feature\People;

use App\Enums\SystemRole;
use App\Models\Agreement;
use App\Models\AgreementTemplate;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\EntityOfficer;
use App\Models\Person;
use App\Models\Role;
use App\Models\User;
use App\Support\Pdf\SafePdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Regressions from the Phase 4 review. */
class PeopleReviewRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['filesystems.documents' => 'local']);
        Notification::fake();
    }

    private function scopedHr(Entity $entity, array $permissions = ['people.view', 'people.manage', 'agreements.manage']): User
    {
        $role = Role::create(['name' => 'scoped-'.$entity->id, 'label' => 'Scoped']);
        $role->syncPermissions($permissions);

        return User::factory()->withRole($role, $entity)->create();
    }

    private function engage(Person $person, Entity $entity): Engagement
    {
        return Engagement::query()->create(['person_id' => $person->id, 'entity_id' => $entity->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01']);
    }

    public function test_changing_your_email_does_not_link_someone_elses_person_record(): void
    {
        $cfo = Person::factory()->create(['email' => 'cfo@example.com']);
        $attacker = User::factory()->create(['email' => 'cfo@example.com', 'email_verified_at' => null]);

        $this->post(route('login.store'), ['email' => 'cfo@example.com', 'password' => 'password']);

        $this->assertAuthenticatedAs($attacker);
        $this->assertNull($cfo->fresh()->user_id);
    }

    public function test_admin_created_accounts_link_on_first_login(): void
    {
        $person = Person::factory()->create(['email' => 'new@example.com']);
        $this->actingAs($this->owner())->post(route('admin.users.store'), ['name' => 'New', 'email' => 'new@example.com', 'locale' => 'en', 'is_active' => true, 'assignments' => []]);
        auth()->logout();
        User::query()->where('email', 'new@example.com')->update(['password' => bcrypt('password')]);

        $this->post(route('login.store'), ['email' => 'new@example.com', 'password' => 'password']);

        $this->assertNotNull($person->fresh()->user_id);
    }

    public function test_scoped_hr_cannot_pull_in_people_of_other_entities(): void
    {
        [$x, $y] = Entity::factory()->count(2)->create();
        $ceoOfY = Person::factory()->create();
        $this->engage($ceoOfY, $y);
        $hr = $this->scopedHr($x);

        $this->actingAs($hr)->post(route('engagements.store', $ceoOfY), [
            'entity_id' => $x->id, 'type' => 'employment', 'title' => 'x', 'start_date' => '2026-01-01', 'status' => 'active', 'fte' => '1',
        ])->assertForbidden();
        $this->assertSame(1, $ceoOfY->engagements()->count());
    }

    public function test_agreements_cannot_reveal_unseen_people_or_pay(): void
    {
        [$x, $y] = Entity::factory()->count(2)->create();
        $stranger = Person::factory()->create(['tax_id' => 'SECRET-TAX']);
        $this->engage($stranger, $y);
        $employee = Person::factory()->create(['email' => 'e@example.com', 'tax_id' => 'OWN-TAX']);
        $engagement = $this->engage($employee, $x);
        $pay = $engagement->compensations()->create(['amount' => '9999', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        $template = AgreementTemplate::query()->create(['name' => 'T', 'type' => 'nda', 'body' => '<p>{{person.tax_id}} {{compensation.amount}} {{person.legal_name}}</p>']);
        // Scoped HR: may manage people and agreements in X, but no compensation.view.
        $hr = $this->scopedHr($x, ['people.view', 'agreements.manage']);
        $base = ['entity_id' => $x->id, 'template_id' => $template->id, 'type' => 'nda', 'title' => 'NDA', 'auto_renew' => false, 'sequential' => true];

        $this->actingAs($hr)->post(route('people.agreements.store'), [...$base, 'person_id' => $stranger->id])->assertSessionHasErrors('person_id');
        $this->actingAs($hr)->post(route('people.agreements.store'), [...$base, 'person_id' => $employee->id, 'engagement_id' => $engagement->id, 'compensation_id' => $pay->id])->assertSessionHasErrors('compensation_id');

        $this->actingAs($hr)->post(route('people.agreements.store'), [...$base, 'person_id' => $employee->id])->assertSessionHasNoErrors();
        $body = Agreement::query()->sole()->body_html;
        $this->assertStringNotContainsString('OWN-TAX', $body, 'tax ID needs people.manage');
        $this->assertStringContainsString('{{person.tax_id}}', $body);
        $this->assertStringContainsString(e($employee->legal_name), $body);

        $this->actingAs($hr)->get(route('people.agreements.create', ['person' => $stranger->id]))->assertInertia(fn ($p) => $p->where('person', null));
    }

    public function test_signer_addresses_come_from_the_records(): void
    {
        $entity = Entity::factory()->create();
        $director = Person::factory()->create(['email' => 'dan@example.com']);
        EntityOfficer::query()->create(['entity_id' => $entity->id, 'person_id' => $director->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2020-01-01']);
        $employee = Person::factory()->create(['email' => 'jane@example.com']);
        $this->engage($employee, $entity);
        $template = AgreementTemplate::query()->create(['name' => 'T', 'type' => 'nda', 'body' => '<p>x</p>']);

        $this->actingAs($this->owner())->post(route('people.agreements.store'), [
            'entity_id' => $entity->id, 'person_id' => $employee->id, 'template_id' => $template->id, 'type' => 'nda', 'title' => 'NDA', 'auto_renew' => false, 'sequential' => true,
            'signers' => [
                ['role' => 'employee', 'person_id' => $employee->id, 'name' => 'Jane', 'email' => 'attacker@example.com'],
                ['role' => 'company', 'person_id' => $director->id, 'name' => 'Dan', 'email' => 'attacker@example.com'],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertSame(['jane@example.com', 'dan@example.com'], Agreement::query()->sole()->signers()->orderBy('position')->pluck('email')->all());
    }

    public function test_payout_approval_rules(): void
    {
        $entity = Entity::factory()->create();
        $hrUser = $this->userWithRole(SystemRole::Hr);
        $self = Person::factory()->create(['user_id' => $hrUser->id, 'payout_pending' => ['iban' => 'MINE'], 'payout_pending_at' => now()]);
        $this->engage($self, $entity);

        $this->actingAs($hrUser)->post(route('persons.payout', $self), ['approve' => true, 'pending_at' => $self->payout_pending_at->toIso8601String()])->assertForbidden();

        // A stale view cannot approve a newer request.
        $other = Person::factory()->create(['payout_pending' => ['iban' => 'NEW'], 'payout_pending_at' => now()]);
        $this->actingAs($this->owner())->post(route('persons.payout', $other), ['approve' => true, 'pending_at' => now()->subHour()->toIso8601String()])->assertSessionHasErrors('payout');
        $this->assertNull($other->fresh()->payout_details);
    }

    public function test_portal_hides_hr_notes_and_drafts(): void
    {
        $entity = Entity::factory()->create();
        $user = User::factory()->create();
        $person = Person::factory()->create(['user_id' => $user->id]);
        $engagement = Engagement::query()->create(['person_id' => $person->id, 'entity_id' => $entity->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01', 'notes' => 'flight risk']);
        Agreement::query()->create(['entity_id' => $entity->id, 'person_id' => $person->id, 'engagement_id' => $engagement->id, 'type' => 'nda', 'title' => 'Draft NDA', 'created_by' => $this->owner()->id]);

        $this->actingAs($user)->get(route('portal'))->assertInertia(fn ($p) => $p->where('engagements.0.notes', null)->has('agreements', 0));
        $this->actingAs($user)->get(route('people.agreements.show', Agreement::query()->sole()))->assertForbidden();
    }

    public function test_pay_used_by_an_agreement_cannot_be_deleted(): void
    {
        $entity = Entity::factory()->create();
        $person = Person::factory()->create();
        $engagement = $this->engage($person, $entity);
        $pay = $engagement->compensations()->create(['amount' => '1', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);
        Agreement::query()->create(['entity_id' => $entity->id, 'person_id' => $person->id, 'engagement_id' => $engagement->id, 'compensation_id' => $pay->id, 'type' => 'nda', 'title' => 'NDA', 'created_by' => $this->owner()->id]);

        $this->actingAs($this->owner())->delete(route('compensations.destroy', $pay))->assertSessionHasErrors('compensation');
        $this->assertNotNull($pay->fresh());
        // …and a person with agreements is archived, not deleted.
        $this->assertTrue($person->isReferenced());
    }

    public function test_pdfs_cannot_embed_server_files(): void
    {
        $pdf = SafePdf::view('agreements.document', ['agreement' => new Agreement(['title' => 'x']), 'signers' => collect(), 'certificate' => false]);
        $chroot = $pdf->getDomPDF()->getOptions()->getChroot();

        $this->assertSame([storage_path('framework/dompdf-chroot')], $chroot);
        $this->assertFalse($pdf->getDomPDF()->getOptions()->getIsRemoteEnabled());
    }
}
