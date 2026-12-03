<?php

namespace Tests\Feature\People;

use App\Enums\SystemRole;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\Person;
use App\Models\PersonDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DirectoryOnboardingTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_directory_shows_who_still_has_onboarding_to_finish(): void
    {
        Storage::fake((string) config('filesystems.documents'));
        $entity = Entity::factory()->create();
        $user = User::factory()->withRole(SystemRole::Employee)->create();
        $anna = Person::factory()->create(['legal_name' => 'Anna Koval', 'user_id' => $user->id, 'date_of_birth' => '1990-01-01', 'phone' => '1',
            'citizenship' => 'UA', 'tax_residency' => 'UA', 'tax_id' => '1', 'address' => 'Kyiv']);
        Engagement::query()->create(['person_id' => $anna->id, 'entity_id' => $entity->id, 'type' => 'contractor', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $shareholder = Person::factory()->create(['legal_name' => 'Bob Owner']);   // nothing to onboard
        $hr = User::factory()->owner()->create();

        $row = fn (Person $p, array $query = []) => collect($this->actingAs($hr)->get(route('persons.index', $query))->assertOk()->inertiaProps('persons.data'))
            ->firstWhere('id', $p->id);

        $this->assertNull($row($shareholder)['onboarding']);
        $this->assertSame(['profile' => ['done' => 6, 'total' => 8], 'identity' => 'missing', 'payout' => 'missing', 'toSign' => 0, 'waitingOn' => 'person'], $row($anna)['onboarding']);

        // Anna does her part: now it's on HR.
        $this->actingAs($user)->post(route('persons.documents.store', $anna), ['type' => 'passport', 'expires_on' => now()->addYear()->toDateString(), 'file' => UploadedFile::fake()->image('id.jpg')])->assertSessionHasNoErrors();
        $this->actingAs($user)->put(route('portal.payout'), ['iban' => 'PT50 0002 0123 1234 5678 9015 4'])->assertSessionHasNoErrors();
        $o = $row($anna)['onboarding'];
        $this->assertSame(['unverified', 'pending', 'hr'], [$o['identity'], $o['payout'], $o['waitingOn']]);
        $this->assertSame([$anna->id], collect($this->actingAs($hr)->get(route('persons.index', ['pending' => 1]))->inertiaProps('persons.data'))->pluck('id')->all());

        $this->actingAs($hr)->post(route('persons.documents.verify', PersonDocument::query()->sole()))->assertSessionHasNoErrors();
        $this->actingAs($hr)->post(route('persons.payout', $anna), ['approve' => true, 'pending_at' => $anna->fresh()->payout_pending_at->toIso8601String()])->assertSessionHasNoErrors();
        $this->assertNull($row($anna)['onboarding']['waitingOn']);
        $this->assertSame([], $this->actingAs($hr)->get(route('persons.index', ['pending' => 1]))->inertiaProps('persons.data'));

        // Not for people.view alone.
        $viewer = User::factory()->withRole(SystemRole::Auditor)->create();
        $this->actingAs($viewer)->get(route('persons.index'))->assertInertia(fn ($p) => $p->where('persons.data', fn ($rows) => collect($rows)->every(fn ($r) => $r['onboarding'] === null)));
    }
}
