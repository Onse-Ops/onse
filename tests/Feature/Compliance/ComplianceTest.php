<?php

namespace Tests\Feature\Compliance;

use App\Actions\Holding\DeleteEntity;
use App\Audit\ActivityRecord;
use App\Compliance\ComplianceExport;
use App\Compliance\ComplianceSettings;
use App\Compliance\Parties;
use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\ComplianceRequest;
use App\Models\Entity;
use App\Models\EntityOfficer;
use App\Models\EntityOwnership;
use App\Models\Person;
use App\Models\PersonDocument;
use App\Models\Role;
use App\Models\User;
use App\Notifications\ComplianceDocumentsRequested;
use App\Notifications\PersonDocumentExpiring;
use App\People\ProfileCompleteness;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;
use ZipArchive;

/**
 * Compliance (KYC) of officers and beneficial owners.
 *
 * The holding in every test:
 *   Alice 60% of Holdco, Holdco 50% of Opco → Alice 30% of Opco (indirect)
 *   Bob 20% of Opco (below the 25% threshold)
 *   Carol director of Opco; Dave director of Other only.
 */
class ComplianceTest extends TestCase
{
    use RefreshDatabase;

    private Entity $holdco;

    private Entity $opco;

    private Entity $other;

    private Person $alice;

    private Person $bob;

    private Person $carol;

    private Person $dave;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('filesystems.documents'));

        $this->holdco = Entity::factory()->create(['name' => 'Holdco']);
        $this->opco = Entity::factory()->create(['name' => 'Opco']);
        $this->other = Entity::factory()->create(['name' => 'Other']);
        $this->alice = Person::factory()->create(['legal_name' => 'Alice Owner']);
        $this->bob = Person::factory()->create(['legal_name' => 'Bob Minor']);
        $this->carol = Person::factory()->create(['legal_name' => 'Carol Director']);
        $this->dave = Person::factory()->create(['legal_name' => 'Dave Elsewhere']);

        $this->own($this->holdco, person: $this->alice, percent: '60');
        $this->own($this->opco, entity: $this->holdco, percent: '50');
        $this->own($this->opco, person: $this->bob, percent: '20');
        $this->officer($this->opco, $this->carol);
        $this->officer($this->other, $this->dave);
    }

    private function own(Entity $of, ?Person $person = null, ?Entity $entity = null, string $percent = '100'): void
    {
        EntityOwnership::query()->create([
            'entity_id' => $of->id, 'owner_person_id' => $person?->id, 'owner_entity_id' => $entity?->id,
            'percentage' => $percent, 'effective_from' => '2020-01-01',
        ]);
    }

    private function officer(Entity $entity, Person $person): void
    {
        EntityOfficer::query()->create(['entity_id' => $entity->id, 'person_id' => $person->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2020-01-01']);
    }

    /** @param list<string> $permissions */
    private function userWith(array $permissions, ?Entity $entity = null): User
    {
        $role = Role::create(['name' => 'r'.uniqid(), 'label' => 'r']);
        $role->syncPermissions($permissions);

        return User::factory()->withRole($role, $entity)->create();
    }

    private function loginFor(Person $person): User
    {
        $user = User::factory()->withRole(SystemRole::Employee)->create();
        $person->forceFill(['user_id' => $user->id])->save();

        return $user;
    }

    /** @param array<string, mixed> $attributes */
    private function document(Person $person, string $type, array $attributes = []): PersonDocument
    {
        $path = 'people/'.$person->id.'/'.uniqid().'.enc';
        Storage::disk((string) config('filesystems.documents'))->put($path, Crypt::encryptString("%PDF {$type} of {$person->legal_name}"));

        return PersonDocument::query()->create([
            'person_id' => $person->id, 'type' => $type, 'path' => $path,
            'original_name' => $type.'.pdf', 'mime' => 'application/pdf', 'size' => 20,
            ...$attributes,
        ]);
    }

    public function test_parties_are_officers_and_owners_over_the_threshold_through_any_chain(): void
    {
        $parties = app(Parties::class)->of($this->opco->id);
        $byPerson = collect($parties)->keyBy('personId');

        $this->assertEqualsCanonicalizing([$this->carol->id, $this->alice->id], $byPerson->keys()->all());
        $this->assertTrue($byPerson[$this->carol->id]->isOfficer());
        $this->assertSame('30.00', $byPerson[$this->alice->id]->sharePercent());
        $this->assertSame([[$this->holdco->id]], $byPerson[$this->alice->id]->chains);

        // A second, direct holding adds up; a lower threshold brings Bob in.
        $this->own($this->opco, person: $this->alice, percent: '5');
        ComplianceSettings::save([...ComplianceSettings::all(), 'ubo_threshold' => 20]);
        app()->forgetScopedInstances();
        $byPerson = collect(app(Parties::class)->of($this->opco->id))->keyBy('personId');
        $this->assertSame('35.00', $byPerson[$this->alice->id]->sharePercent());
        $this->assertTrue($byPerson[$this->bob->id]->isOwner);

        $this->assertEqualsCanonicalizing([$this->holdco->id, $this->opco->id], app(Parties::class)->entityIdsOf($this->alice->id));
        $this->assertSame([$this->other->id], app(Parties::class)->entityIdsOf($this->dave->id));
    }

    public function test_diamond_holdings_stay_linear_and_keep_a_few_example_chains(): void
    {
        // 18 layers of two companies, each holding half of both below: 2^18 paths.
        $target = Entity::factory()->create();
        $below = [$target];
        for ($layer = 0; $layer < 18; $layer++) {
            $above = [Entity::factory()->create(), Entity::factory()->create()];
            foreach ($below as $company) {
                foreach ($above as $holder) {
                    $this->own($company, entity: $holder, percent: '50');
                }
            }
            $below = $above;
        }
        foreach ($below as $top) {
            $this->own($top, person: $this->dave, percent: '100');
        }
        app()->forgetScopedInstances();

        $start = microtime(true);
        $dave = collect(app(Parties::class)->of($target->id))->firstWhere('personId', $this->dave->id);
        $this->assertLessThan(5, microtime(true) - $start);
        $this->assertNotNull($dave);
        $this->assertTrue($dave->isOwner);
        $this->assertSame('100.00', $dave->sharePercent());
        $this->assertCount(Parties::MAX_CHAINS, $dave->chains);
    }

    public function test_files_kept_for_a_company_never_feed_hr_flows(): void
    {
        $this->document($this->carol, 'passport', ['entity_id' => $this->opco->id, 'number' => 'SECRET123']);

        $identity = collect(ProfileCompleteness::for($this->carol)['items'])->firstWhere('key', 'identity_document');
        $this->assertFalse($identity['done']);
        $this->assertSame(0, $this->carol->documents()->general()->count());
    }

    public function test_hr_sees_identity_papers_but_never_money_documents_or_company_files(): void
    {
        $hr = $this->userWith(['people.view', 'people.manage'], $this->opco);
        $passport = $this->document($this->carol, 'passport');
        $funds = $this->document($this->carol, 'source_of_funds');
        $forOpco = $this->document($this->carol, 'proof_of_address', ['entity_id' => $this->opco->id]);

        $this->actingAs($hr)->get(route('persons.documents.show', $passport))->assertOk();
        $this->actingAs($hr)->get(route('persons.documents.show', $funds))->assertForbidden();
        $this->actingAs($hr)->get(route('persons.documents.show', $forOpco))->assertForbidden();
        $this->actingAs($hr)->post(route('persons.documents.verify', $funds))->assertForbidden();
        $this->actingAs($hr)->delete(route('persons.documents.destroy', $funds))->assertForbidden();

        // The person page lists only what HR may open, and HR can't upload money papers.
        $this->actingAs($hr)->get(route('persons.show', $this->carol))->assertInertia(fn (Assert $page) => $page
            ->where('documents', fn ($rows) => collect($rows)->pluck('id')->all() === [$passport->id])
            ->where('documentTypes', fn ($types) => ! collect($types)->pluck('value')->contains('source_of_funds')));
        $this->actingAs($hr)->post(route('persons.documents.store', $this->carol), [
            'type' => 'source_of_funds', 'file' => UploadedFile::fake()->createWithContent('sof.pdf', '%PDF x'),
        ])->assertForbidden();
    }

    public function test_compliance_sees_only_parties_of_its_companies_and_files_kept_for_them(): void
    {
        $viewer = $this->userWith(['entities.view', 'compliance.view'], $this->opco);
        $carolFunds = $this->document($this->carol, 'source_of_funds');
        $alicePassport = $this->document($this->alice, 'passport');      // indirect owner of Opco
        $aliceForHoldco = $this->document($this->alice, 'source_of_funds', ['entity_id' => $this->holdco->id]);
        $davePassport = $this->document($this->dave, 'passport');        // Other only
        $bobPassport = $this->document($this->bob, 'passport');          // below the threshold

        $this->actingAs($viewer)->get(route('persons.documents.show', $carolFunds))->assertOk();
        $this->actingAs($viewer)->get(route('persons.documents.show', $alicePassport))->assertOk();
        $this->actingAs($viewer)->get(route('persons.documents.show', $aliceForHoldco))->assertForbidden();
        $this->actingAs($viewer)->get(route('persons.documents.show', $davePassport))->assertForbidden();
        $this->actingAs($viewer)->get(route('persons.documents.show', $bobPassport))->assertForbidden();

        // Viewing is not handling.
        $this->actingAs($viewer)->post(route('persons.documents.verify', $carolFunds))->assertForbidden();
        $this->actingAs($viewer)->post(route('persons.documents.store', $this->carol), [
            'type' => 'passport', 'file' => UploadedFile::fake()->createWithContent('p.pdf', '%PDF x'),
        ])->assertForbidden();

        // Every opened file is in the log, in the compliance area for money papers.
        $this->assertTrue(ActivityRecord::query()->where('event', 'document_viewed')->where('area', 'compliance')->exists());
    }

    public function test_the_tab_shows_statuses_and_only_to_compliance(): void
    {
        $this->document($this->carol, 'passport', ['verified_at' => now()]);
        $this->document($this->carol, 'proof_of_address', ['issued_on' => now()->subMonths(5)->toDateString(), 'verified_at' => now()]); // too old (3 months)
        $this->document($this->alice, 'national_id');                                            // not verified yet
        $this->document($this->alice, 'source_of_funds', ['entity_id' => $this->other->id]);    // kept for another company

        $viewer = $this->userWith(['entities.view', 'compliance.view'], $this->opco);
        $this->actingAs($viewer)->get(route('holding.entities.show', $this->opco))->assertInertia(fn (Assert $page) => $page
            ->where('compliance.threshold', 25)
            ->where('compliance.canManage', false)
            ->where('compliance.parties', function ($parties) {
                $byName = collect($parties)->keyBy('person.name');
                $req = fn (string $name) => collect($byName[$name]['requirements'])->pluck('status', 'key')->all();

                return $req('Carol Director') === ['identity' => 'ok', 'proof_of_address' => 'expired']
                    && $req('Alice Owner') === ['identity' => 'pending', 'proof_of_address' => 'missing', 'source_of_funds' => 'missing']
                    && $byName['Alice Owner']['owner']['percent'] === '30.00'
                    && $byName['Alice Owner']['owner']['chains'] === [[null]]  // Holdco not visible to this viewer
                    && collect($byName['Alice Owner']['documents'])->pluck('type')->all() === ['national_id'];
            }));

        $this->actingAs($this->userWith(['entities.view', 'people.manage'], $this->opco))
            ->get(route('holding.entities.show', $this->opco))
            ->assertInertia(fn (Assert $page) => $page->where('compliance', null));
    }

    public function test_compliance_managers_upload_and_verify_for_parties_of_their_company_only(): void
    {
        $manager = $this->userWith(['entities.view', 'compliance.view', 'compliance.manage'], $this->opco);
        $file = fn () => UploadedFile::fake()->createWithContent('sof.pdf', '%PDF funds');

        $this->actingAs($manager)->post(route('persons.documents.store', $this->alice), [
            'type' => 'source_of_funds', 'entity_id' => $this->opco->id, 'description' => 'Sale of a flat', 'file' => $file(),
        ])->assertSessionHasNoErrors();
        $doc = PersonDocument::query()->latest('id')->firstOrFail();
        $this->assertSame($this->opco->id, $doc->entity_id);
        $this->assertSame('Sale of a flat', $doc->description);

        $this->actingAs($manager)->post(route('persons.documents.verify', $doc))->assertSessionHasNoErrors();
        $this->assertNotNull($doc->fresh()?->verified_at);

        // Not for a company they don't manage, nor for its people, nor for strangers.
        $this->actingAs($manager)->post(route('persons.documents.store', $this->alice), [
            'type' => 'source_of_funds', 'entity_id' => $this->holdco->id, 'file' => $file(),
        ])->assertForbidden();
        $this->actingAs($manager)->post(route('persons.documents.store', $this->dave), [
            'type' => 'passport', 'file' => $file(),
        ])->assertForbidden();
        $this->actingAs($manager)->post(route('persons.documents.store', $this->bob), [
            'type' => 'passport', 'entity_id' => $this->opco->id, 'file' => $file(),
        ])->assertForbidden();
        $this->assertSame(1, PersonDocument::query()->count());
    }

    public function test_the_person_uploads_their_own_but_never_verifies_them(): void
    {
        $alice = $this->loginFor($this->alice);
        $owner = $this->owner();
        $this->owner(); // a second owner, so nobody is the only one who could verify

        $this->actingAs($alice)->post(route('persons.documents.store', $this->alice), [
            'type' => 'source_of_funds', 'file' => UploadedFile::fake()->createWithContent('sof.pdf', '%PDF mine'),
        ])->assertSessionHasNoErrors();
        $doc = PersonDocument::query()->latest('id')->firstOrFail();

        $this->actingAs($alice)->post(route('persons.documents.verify', $doc))->assertForbidden();
        // A company file only for a company that must know them.
        $this->actingAs($alice)->post(route('persons.documents.store', $this->alice), [
            'type' => 'source_of_funds', 'entity_id' => $this->other->id, 'file' => UploadedFile::fake()->createWithContent('x.pdf', '%PDF x'),
        ])->assertForbidden();

        // What compliance put on their file is not theirs to remove.
        $byCompliance = $this->document($this->alice, 'bank_reference', ['entity_id' => $this->opco->id, 'uploaded_by_id' => $owner->id]);
        $this->actingAs($alice)->delete(route('persons.documents.destroy', $byCompliance))->assertForbidden();
        $this->actingAs($alice)->delete(route('persons.documents.destroy', $doc))->assertSessionHasNoErrors();
        $doc = $this->document($this->alice, 'passport', ['uploaded_by_id' => $alice->id]);

        // An owner who is the person can't verify their own either.
        $this->alice->forceFill(['user_id' => $owner->id])->save();
        $this->actingAs($owner)->post(route('persons.documents.verify', $doc->fresh()))->assertForbidden();
    }

    public function test_requests_mail_the_persons_login_once_a_day_with_what_is_missing(): void
    {
        Notification::fake();
        $manager = $this->userWith(['entities.view', 'compliance.view', 'compliance.manage'], $this->opco);
        $alice = $this->loginFor($this->alice);
        $this->document($this->alice, 'passport', ['verified_at' => now()]);

        $this->actingAs($manager)->post(route('holding.entities.compliance.request', $this->opco), ['person_id' => $this->alice->id])
            ->assertSessionHasNoErrors();
        Notification::assertSentTo($alice, ComplianceDocumentsRequested::class, fn ($n) => $n->request->requirements === ['proof_of_address', 'source_of_funds']);
        $this->assertTrue(ActivityRecord::query()->where('event', 'documents_requested')->where('area', 'compliance')->where('entity_id', $this->opco->id)->exists());

        $this->actingAs($manager)->post(route('holding.entities.compliance.request', $this->opco), ['person_id' => $this->alice->id])
            ->assertSessionHasErrors('person_id');
        $this->assertSame(1, ComplianceRequest::query()->count());

        // The person sees what is asked on their documents step.
        $this->actingAs($alice)->get(route('portal.profile', ['step' => 'documents']))->assertInertia(fn (Assert $page) => $page
            ->where('requested.0.company', 'Opco')
            ->where('requested.0.items', ['Proof of address', 'Source of funds']));

        // No login, not a party, no permission: refused.
        $this->actingAs($manager)->post(route('holding.entities.compliance.request', $this->opco), ['person_id' => $this->carol->id])
            ->assertSessionHasErrors('person_id');
        $this->actingAs($manager)->post(route('holding.entities.compliance.request', $this->opco), ['person_id' => $this->dave->id])
            ->assertSessionHasErrors('person_id');
        $this->actingAs($this->userWith(['entities.view', 'compliance.view'], $this->opco))
            ->post(route('holding.entities.compliance.request', $this->opco), ['person_id' => $this->alice->id])->assertForbidden();
        Notification::assertSentTimes(ComplianceDocumentsRequested::class, 1);
    }

    public function test_the_pack_holds_the_summary_and_current_files_and_can_be_encrypted(): void
    {
        $viewer = $this->userWith(['entities.view', 'compliance.view'], $this->opco);
        $passport = $this->document($this->carol, 'passport');
        $this->document($this->carol, 'national_id', ['expires_on' => now()->subDay()->toDateString()]); // expired: left out
        $this->document($this->dave, 'passport');                                                       // not a party

        $response = $this->actingAs($viewer)->post(route('holding.entities.compliance.export', $this->opco))->assertOk();
        $zip = new ZipArchive;
        $zip->open($response->baseResponse->getFile()->getPathname());
        $names = array_map(fn (int $i) => (string) $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
        sort($names);
        $this->assertSame(['01 Carol Director/passport-'.$passport->id.'.pdf', 'summary.pdf'], $names);
        $this->assertSame('%PDF passport of Carol Director', $zip->getFromName('01 Carol Director/passport-'.$passport->id.'.pdf'));
        $zip->close();

        // A summary line, plus one per person naming only their own files.
        $logs = ActivityRecord::query()->where('event', 'compliance_exported')->orderBy('id')->get();
        $this->assertSame(['compliance', 'compliance'], $logs->pluck('area')->all());
        $this->assertSame(1, $logs[0]->properties['documents']);
        $this->assertArrayNotHasKey('document_ids', $logs[0]->properties->toArray());
        $this->assertSame([$passport->id], $logs[1]->properties['document_ids']);
        $this->assertFalse($logs[1]->properties['encrypted']);
        $this->assertSame([], glob(storage_path('app/compliance-exports/part-*')) ?: [], 'decrypted parts are removed');

        // With a password every entry is AES-256 and unreadable without it.
        $response = $this->actingAs($viewer)->post(route('holding.entities.compliance.export', $this->opco), ['password' => 'correct horse battery'])->assertOk();
        $zip = new ZipArchive;
        $zip->open($response->baseResponse->getFile()->getPathname());
        $this->assertSame(ZipArchive::EM_AES_256, $zip->statName('summary.pdf')['encryption_method'] ?? null);
        $this->assertFalse($zip->getFromName('summary.pdf'));
        $zip->setPassword('correct horse battery');
        $this->assertStringStartsWith('%PDF', (string) $zip->getFromName('summary.pdf'));
        $zip->close();
        $this->assertStringNotContainsString('correct horse', (string) json_encode(ActivityRecord::query()->latest('id')->first()?->properties));

        $this->actingAs($viewer)->postJson(route('holding.entities.compliance.export', $this->opco), ['password' => 'short'])->assertUnprocessable();
        $this->actingAs($this->userWith(['entities.view', 'compliance.view'], $this->other))
            ->post(route('holding.entities.compliance.export', $this->opco))->assertForbidden();
    }

    public function test_the_sweep_removes_only_stale_export_leftovers(): void
    {
        $dir = ComplianceExport::directory();
        file_put_contents($old = $dir.'/pack-old', 'x');
        touch($old, time() - ComplianceExport::MAX_AGE_SECONDS - 60);
        file_put_contents($fresh = $dir.'/pack-fresh', 'x');

        $this->assertSame(1, ComplianceExport::sweep());
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($fresh);
        unlink($fresh);
        $this->assertSame('700', substr(sprintf('%o', fileperms($dir)), -3));
    }

    public function test_reminders_go_to_the_person_and_compliance_managers_once(): void
    {
        Notification::fake();
        $alice = $this->loginFor($this->alice);
        $opcoManager = $this->userWith(['compliance.manage'], $this->opco);
        $holdcoManager = $this->userWith(['compliance.manage'], $this->holdco);
        $hr = $this->userWith(['people.manage'], $this->opco);
        $this->document($this->alice, 'passport', ['expires_on' => now()->addDays(10)->toDateString()]);
        $this->document($this->alice, 'source_of_funds', ['entity_id' => $this->holdco->id, 'expires_on' => now()->addDays(10)->toDateString()]);
        $this->document($this->alice, 'national_id', ['expires_on' => now()->addDays(90)->toDateString()]);

        $this->artisan('compliance:reminders')->assertSuccessful();
        $this->artisan('compliance:reminders')->assertSuccessful();

        Notification::assertSentToTimes($alice, PersonDocumentExpiring::class, 2);
        Notification::assertSentToTimes($opcoManager, PersonDocumentExpiring::class, 1);   // the passport only
        Notification::assertSentToTimes($holdcoManager, PersonDocumentExpiring::class, 2); // passport + its own file
        Notification::assertNotSentTo($hr, PersonDocumentExpiring::class);
    }

    public function test_settings_need_holding_wide_compliance_manage(): void
    {
        $this->actingAs($this->userWith(['compliance.manage'], $this->opco))->get(route('compliance.settings.edit'))->assertForbidden();

        $global = $this->userWith(['compliance.manage']);
        $this->actingAs($global)->get(route('compliance.settings.edit'))->assertOk();
        $this->actingAs($global)->put(route('compliance.settings.update'), [
            'ubo_threshold' => 10, 'address_max_age_months' => null, 'directors_manage' => false, 'officer' => ['identity'], 'owner' => ['identity', 'source_of_wealth'],
        ])->assertSessionHasNoErrors();
        $this->assertSame(['ubo_threshold' => 10, 'address_max_age_months' => null, 'directors_manage' => false, 'officer' => ['identity'], 'owner' => ['identity', 'source_of_wealth']], ComplianceSettings::all());

        $this->actingAs($global)->put(route('compliance.settings.update'), [
            'ubo_threshold' => 0, 'officer' => ['identity', 'nonsense'], 'owner' => [],
        ])->assertSessionHasErrors(['ubo_threshold', 'officer.1']);
    }

    public function test_hr_needs_the_compliance_role_and_a_company_with_kept_files_cannot_be_deleted(): void
    {
        $hr = Role::findByName(SystemRole::Hr)->id;
        $compliance = Role::findByName(SystemRole::Compliance)->id;
        $this->assertFalse(DB::table('role_permissions')->where('role_id', $hr)->where('permission', 'like', 'compliance.%')->exists());
        $this->assertTrue(DB::table('role_permissions')->where('role_id', $compliance)->where('permission', 'compliance.manage')->exists());
        $finance = Role::findByName(SystemRole::Finance)->id;
        $this->assertTrue(DB::table('role_permissions')->where('role_id', $finance)->where('permission', 'compliance.manage')->exists());

        $this->document($this->alice, 'source_of_funds', ['entity_id' => $this->other->id]);
        $this->assertNotNull(app(DeleteEntity::class)->blocker($this->other));
    }

    public function test_an_active_director_handles_their_own_company_only_while_in_office(): void
    {
        $carol = $this->loginFor($this->carol);
        $access = fn () => $carol->fresh()->access();

        $this->assertTrue($access()->can(Permission::ComplianceManage, $this->opco));
        $this->assertTrue($access()->can(Permission::EntitiesView, $this->opco));
        $this->assertFalse($access()->can(Permission::ComplianceManage, $this->holdco));
        $this->assertFalse($access()->can(Permission::ComplianceManage)); // never global: no settings
        $this->assertFalse($access()->can(Permission::PeopleManage, $this->opco));
        $this->actingAs($carol)->get(route('holding.entities.show', $this->opco))
            ->assertInertia(fn ($page) => $page->where('compliance.canManage', true));
        $this->actingAs($carol)->get(route('compliance.settings.edit'))->assertForbidden();

        // A director still can't verify their own papers.
        $own = $this->document($this->carol, 'passport');
        $this->actingAs($carol)->post(route('persons.documents.verify', $own))->assertForbidden();

        // Other officer roles don't count; nor does an ended office.
        EntityOfficer::query()->create(['entity_id' => $this->holdco->id, 'person_id' => $this->carol->id, 'role' => 'secretary', 'can_sign' => false, 'effective_from' => '2020-01-01']);
        $this->assertFalse($access()->can(Permission::ComplianceView, $this->holdco));
        EntityOfficer::query()->where('entity_id', $this->opco->id)->update(['effective_to' => now()->subDay()->toDateString()]);
        $this->assertFalse($access()->can(Permission::ComplianceView, $this->opco));
        $this->actingAs($carol->fresh())->get(route('holding.entities.show', $this->opco))->assertForbidden();
    }

    public function test_a_company_manager_cannot_appoint_a_director_with_a_login_to_get_compliance(): void
    {
        $manager = $this->userWith(['entities.view', 'entities.manage', 'people.view'], $this->opco);
        $self = Person::factory()->create(['user_id' => $manager->id]);
        $noLogin = Person::factory()->create();
        $appoint = fn (User $by, Person $p, string $role = 'director') => $this->actingAs($by)->post(route('holding.entities.officers.store', $this->opco), [
            'person_id' => $p->id, 'role' => $role, 'can_sign' => false, 'effective_from' => '2024-01-01',
        ]);

        $appoint($manager, $self)->assertSessionHasErrors('person_id');
        $this->assertFalse($manager->fresh()->access()->can(Permission::ComplianceView, $this->opco));
        // Other roles, or people without a login, are fine.
        $appoint($manager, $self, 'secretary')->assertSessionHasNoErrors();
        $appoint($manager, $noLogin)->assertSessionHasNoErrors();

        // Turning someone's secretary record into a director is a grant too;
        // so is reopening an ended directorship. Editing notes is not.
        $record = EntityOfficer::query()->where('person_id', $self->id)->firstOrFail();
        $edit = fn (User $by, EntityOfficer $o, array $changes) => $this->actingAs($by)->put(route('holding.entities.officers.update', [$this->opco, $o]), [
            'person_id' => $o->person_id, 'role' => $o->role->value, 'can_sign' => false,
            'effective_from' => $o->effective_from->toDateString(), 'effective_to' => $o->effective_to?->toDateString(), ...$changes,
        ]);
        $edit($manager, $record, ['role' => 'director'])->assertSessionHasErrors('person_id');

        $carol = $this->loginFor($this->carol);
        $carolRecord = EntityOfficer::query()->where('person_id', $this->carol->id)->firstOrFail();
        $edit($manager, $carolRecord, ['notes' => 'board meeting'])->assertSessionHasNoErrors();
        $edit($manager, $carolRecord, ['effective_to' => '2025-01-01'])->assertSessionHasNoErrors();
        $edit($manager, $carolRecord->fresh(), ['effective_to' => null])->assertSessionHasErrors('person_id');

        // Someone who handles compliance there may.
        $officer = $this->userWith(['entities.view', 'entities.manage', 'people.view', 'compliance.view', 'compliance.manage'], $this->opco);
        $appoint($officer, $self)->assertSessionHasNoErrors();
        $this->assertTrue($manager->fresh()->access()->can(Permission::ComplianceView, $this->opco));
    }

    public function test_linking_a_login_to_a_director_is_the_same_grant(): void
    {
        $login = User::factory()->create();
        $admin = $this->userWith(['users.manage', 'people.view', 'people.manage']);
        $link = fn (User $by, Person $p, ?int $userId) => $this->actingAs($by->fresh())->put(route('persons.update', $p), ['legal_name' => $p->legal_name, 'user_id' => $userId]);
        $record = EntityOfficer::query()->where('person_id', $this->carol->id)->sole();

        $link($admin, $this->carol, $login->id)->assertSessionHasErrors('user_id');
        // Also before they take office; not once they left it.
        $record->forceFill(['effective_from' => now()->addMonth()->toDateString()])->save();
        $link($admin, $this->carol, $login->id)->assertSessionHasErrors('user_id');
        $this->assertNull($this->carol->refresh()->user_id);
        $record->forceFill(['effective_from' => '2020-01-01', 'effective_to' => now()->subDay()->toDateString()])->save();
        $link($admin, $this->carol, $login->id)->assertSessionHasNoErrors();
        $this->assertSame($login->id, $this->carol->refresh()->user_id);

        // Saving someone already linked, and unlinking, stay possible.
        $record->forceFill(['effective_to' => null])->save();
        $link($admin, $this->carol, $login->id)->assertSessionHasNoErrors();
        $link($admin, $this->carol, null)->assertSessionHasNoErrors();
        // People who are no directors are not concerned.
        $link($admin, $this->bob, $login->id)->assertSessionHasNoErrors();
        $link($admin, $this->bob, null)->assertSessionHasNoErrors();

        // It takes compliance in every company they direct.
        $this->officer($this->other, $this->carol);
        $partly = $this->userWith(['users.manage', 'people.view', 'people.manage']);
        $role = Role::create(['name' => 'kyc', 'label' => 'KYC']);
        $role->syncPermissions(['compliance.view', 'compliance.manage']);
        $partly->assignRole($role, $this->opco);
        $link($partly, $this->carol, $login->id)->assertSessionHasErrors('user_id');
        $partly->assignRole($role, $this->other);
        $link($partly, $this->carol, $login->id)->assertSessionHasNoErrors();
        $this->assertTrue($login->fresh()->access()->can(Permission::ComplianceView, $this->opco));

        // The same while directors get no access: turning that on doesn't ask whose login it is.
        $link($admin, $this->carol, null);
        ComplianceSettings::save([...ComplianceSettings::all(), 'directors_manage' => false]);
        $link($admin, $this->carol, $login->id)->assertSessionHasErrors('user_id');
        $link($partly, $this->carol, $login->id)->assertSessionHasNoErrors();
    }

    public function test_signing_in_does_not_link_a_director_by_email(): void
    {
        $signIn = function (Person $p): ?int {
            $user = User::query()->firstWhere('email', $p->email) ?? User::factory()->create(['email' => $p->email]);
            event(new Login('web', $user->fresh(), false));

            return $p->refresh()->user_id;
        };
        $this->carol->update(['email' => 'carol@example.com']);
        $this->bob->update(['email' => 'bob@example.com']);

        $this->assertNotNull($signIn($this->bob), 'others are linked as before');
        $this->assertNull($signIn($this->carol));
        $this->assertFalse(User::query()->firstWhere('email', 'carol@example.com')->access()->can(Permission::ComplianceView, $this->opco));

        ComplianceSettings::save([...ComplianceSettings::all(), 'directors_manage' => false]);
        $this->assertNull($signIn($this->carol), 'it may be turned on later');
        ComplianceSettings::save([...ComplianceSettings::all(), 'directors_manage' => true]);

        // Who handles the files already gets nothing new; neither does a former director.
        $role = Role::create(['name' => 'kyc', 'label' => 'KYC']);
        $role->syncPermissions(['compliance.view', 'compliance.manage']);
        $assignment = User::query()->firstWhere('email', 'carol@example.com')->assignRole($role, $this->opco);
        $this->assertNotNull($signIn($this->carol));
        $assignment->delete();
        $this->carol->forceFill(['user_id' => null])->save();
        EntityOfficer::query()->where('person_id', $this->carol->id)->update(['effective_to' => now()->subDay()->toDateString()]);
        $this->assertNotNull($signIn($this->carol));
    }

    public function test_restoring_an_archived_director_with_a_login_is_a_grant(): void
    {
        $carol = $this->loginFor($this->carol);
        $hr = $this->userWith(['people.view', 'people.manage']);
        $toggle = fn (User $by, Person $p) => $this->actingAs($by->fresh())->post(route('persons.archive', $p));

        $toggle($hr, $this->carol)->assertSessionHasNoErrors();
        $this->assertFalse($carol->fresh()->access()->can(Permission::ComplianceView, $this->opco));
        $toggle($hr, $this->carol->refresh())->assertSessionHasErrors('person');
        $this->assertNotNull($this->carol->refresh()->archived_at);
        $toggle($this->userWith(['people.view', 'people.manage', 'compliance.view', 'compliance.manage']), $this->carol)->assertSessionHasNoErrors();
        $this->assertTrue($carol->fresh()->access()->can(Permission::ComplianceView, $this->opco));

        // Without a login nothing is given back.
        foreach ([1, 2] as $_) {
            $toggle($hr, $this->dave->refresh())->assertSessionHasNoErrors();
        }
        $this->assertNull($this->dave->refresh()->archived_at);
    }

    public function test_a_directorship_that_stays_over_can_be_corrected_and_edits_see_the_current_record(): void
    {
        $this->loginFor($this->carol);
        $manager = $this->userWith(['entities.view', 'entities.manage', 'people.view']);
        $record = EntityOfficer::query()->where('person_id', $this->carol->id)->sole();
        $until = fn (string $date) => $this->actingAs($manager->fresh())->put(route('holding.entities.officers.update', [$this->opco, $record]), [
            'person_id' => $this->carol->id, 'role' => 'director', 'can_sign' => true, 'effective_from' => '2020-01-01', 'effective_to' => $date,
        ]);

        // Over either way: a later date in the past gives nobody anything.
        $record->forceFill(['effective_to' => now()->subYear()->toDateString()])->save();
        $until(now()->subDay()->toDateString())->assertSessionHasNoErrors();
        $this->assertSame(now()->subDay()->toDateString(), $record->refresh()->effective_to?->toDateString());
        // The last day still counts.
        $until(now()->toDateString())->assertSessionHasErrors('person_id');

        // Someone else ends it between loading the record and saving: what
        // looked like a shortening is now an extension.
        $record->forceFill(['effective_to' => null])->save();
        $raced = false;
        EntityOfficer::retrieved(function (EntityOfficer $o) use (&$raced) {
            if (! $raced) {
                $raced = true;
                EntityOfficer::query()->toBase()->where('id', $o->id)->update(['effective_to' => now()->subDay()->toDateString()]);
            }
        });
        $until(now()->addYear()->toDateString())->assertSessionHasErrors('person_id');
        $this->assertTrue($raced);
        $this->assertSame(now()->subDay()->toDateString(), $record->refresh()->effective_to?->toDateString());
    }

    public function test_director_access_can_be_turned_off_and_needs_an_active_login(): void
    {
        $carol = $this->loginFor($this->carol);
        ComplianceSettings::save([...ComplianceSettings::all(), 'directors_manage' => false]);
        $this->assertFalse($carol->fresh()->access()->can(Permission::ComplianceView, $this->opco));

        ComplianceSettings::save([...ComplianceSettings::all(), 'directors_manage' => true]);
        $carol->forceFill(['is_active' => false])->save();
        $this->assertFalse($carol->fresh()->access()->can(Permission::ComplianceView, $this->opco));
    }

    public function test_inactive_users_see_nothing(): void
    {
        $viewer = $this->userWith(['entities.view', 'compliance.view', 'compliance.manage'], $this->opco);
        $viewer->forceFill(['is_active' => false])->save();
        $doc = $this->document($this->carol, 'passport');

        // Signed out on the spot (EnsureUserIsActive), the file never served.
        $this->actingAs($viewer)->get(route('persons.documents.show', $doc))->assertRedirect();
        $this->assertGuest();
    }
}
