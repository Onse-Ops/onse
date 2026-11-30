<?php

namespace Tests\Feature\Auth;

use App\Enums\RoleSource;
use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\Role;
use App\Models\SsoGroupMapping;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Mockery;
use SocialiteProviders\Manager\OAuth2\User as SocialiteUser;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class AuthentikLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'onse.authentik.enabled' => true,
            'services.authentik.base_url' => 'https://auth.example.test',
            'services.authentik.client_id' => 'client',
            'services.authentik.client_secret' => 'secret',
            'services.authentik.redirect' => 'http://localhost/auth/authentik/callback',
        ]);
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function fakeIdentity(array $claims = []): void
    {
        $raw = array_merge([
            'sub' => 'sub-123',
            'email' => 'Jane@Example.com',
            'email_verified' => true,
            'name' => 'Jane Doe',
            'groups' => [],
        ], $claims);

        $identity = (new SocialiteUser)->setRaw($raw)->map([
            'id' => $raw['sub'],
            'email' => $raw['email'],
            'name' => $raw['name'],
            'nickname' => $raw['preferred_username'] ?? null,
        ]);

        $provider = Mockery::mock(AbstractProvider::class);
        $provider->shouldReceive('setScopes')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn($identity);

        Socialite::shouldReceive('driver')->with('authentik')->andReturn($provider);
    }

    private function ssoCallback(): TestResponse
    {
        return $this->get(route('auth.authentik.callback', ['code' => 'abc', 'state' => 'xyz']));
    }

    public function test_routes_are_404_when_sso_is_disabled(): void
    {
        config(['onse.authentik.enabled' => false]);

        $this->get(route('auth.authentik.redirect'))->assertNotFound();
        $this->get(route('auth.authentik.callback'))->assertNotFound();
    }

    public function test_sso_counts_as_disabled_without_credentials(): void
    {
        config(['services.authentik.client_secret' => null]);

        $this->get(route('auth.authentik.redirect'))->assertNotFound();
    }

    public function test_redirect_goes_to_authentik_with_oidc_scopes(): void
    {
        $response = $this->get(route('auth.authentik.redirect'));

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertStringStartsWith('https://auth.example.test/application/o/authorize/', $location);
        $this->assertStringContainsString('scope=openid+profile+email', $location);
        $this->assertStringContainsString('client_id=client', $location);
    }

    public function test_first_login_provisions_user_with_default_role(): void
    {
        $this->fakeIdentity();

        $this->ssoCallback()->assertRedirect(route('dashboard', absolute: false));

        $user = User::query()->where('email', 'jane@example.com')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('sub-123', $user->authentik_sub);
        $this->assertSame('Jane Doe', $user->name);
        $this->assertNull($user->password);
        $this->assertNotNull($user->last_login_at);
        $this->assertTrue($user->roleAssignments()->whereHas('role', fn ($q) => $q->where('name', 'employee'))->exists());
        $this->assertSame('authentik', session('auth_method'));

        $login = Activity::query()->where('event', 'login')->latest('id')->firstOrFail();
        $this->assertSame('authentik', $login->properties['method']);
    }

    public function test_auto_provisioning_can_be_disabled(): void
    {
        config(['onse.authentik.auto_provision' => false]);
        $this->fakeIdentity();

        $this->ssoCallback()->assertRedirect(route('login'))->assertSessionHas('error');

        $this->assertGuest();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseHas('activity_log', ['event' => 'login_failed']);
    }

    public function test_owner_is_never_given_as_default_role(): void
    {
        config(['onse.authentik.default_role' => 'owner']);
        $this->fakeIdentity();

        $this->ssoCallback();

        $this->assertFalse(User::query()->firstOrFail()->access()->isOwner);
    }

    public function test_existing_user_is_linked_by_email(): void
    {
        $existing = User::factory()->create(['email' => 'jane@example.com']);
        $this->fakeIdentity();

        $this->ssoCallback();

        $this->assertAuthenticatedAs($existing);
        $this->assertSame('sub-123', $existing->fresh()->authentik_sub);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_linked_user_is_found_by_sub_even_if_email_changed(): void
    {
        $existing = User::factory()->sso('sub-123')->create(['email' => 'old@example.com']);
        $this->fakeIdentity(['email' => 'new@example.com', 'name' => 'Jane Renamed']);

        $this->ssoCallback();

        $this->assertAuthenticatedAs($existing);
        $this->assertSame('new@example.com', $existing->fresh()->email);
        $this->assertSame('Jane Renamed', $existing->fresh()->name);
    }

    public function test_email_owned_by_another_sso_identity_is_refused(): void
    {
        User::factory()->sso('someone-else')->create(['email' => 'jane@example.com']);
        $this->fakeIdentity();

        $this->ssoCallback()->assertRedirect(route('login'))->assertSessionHas('error');

        $this->assertGuest();
    }

    public function test_unverified_email_is_not_linked_when_verification_is_required(): void
    {
        config(['onse.authentik.require_verified_email' => true]);
        User::factory()->create(['email' => 'jane@example.com']);
        $this->fakeIdentity(['email_verified' => false]);

        $this->ssoCallback()->assertSessionHas('error');

        $this->assertGuest();
        $this->assertNull(User::query()->firstOrFail()->authentik_sub);
    }

    public function test_deactivated_user_cannot_sign_in(): void
    {
        User::factory()->sso('sub-123')->inactive()->create();
        $this->fakeIdentity();

        $this->ssoCallback()->assertRedirect(route('login'))->assertSessionHas('error');

        $this->assertGuest();
    }

    public function test_groups_map_to_global_and_entity_roles(): void
    {
        $entity = Entity::factory()->create(['code' => 'ACME']);
        SsoGroupMapping::create(['group' => 'onse-finance', 'role_id' => Role::findByName(SystemRole::Finance)->id]);
        SsoGroupMapping::create(['group' => 'onse-managers-acme', 'role_id' => Role::findByName(SystemRole::Manager)->id, 'entity_id' => $entity->id]);
        SsoGroupMapping::create(['group' => 'unrelated', 'role_id' => Role::findByName(SystemRole::Auditor)->id]);
        $this->fakeIdentity(['groups' => ['ONSE-Finance', 'onse-managers-acme']]);

        $this->ssoCallback();

        $user = User::query()->firstOrFail();
        $sso = $user->roleAssignments()->where('source', RoleSource::Sso)->with('role')->get();
        $this->assertEqualsCanonicalizing(['finance@*', 'manager@'.$entity->id], $sso->map(fn ($a) => $a->role->name.'@'.($a->entity_id ?? '*'))->all());
        $this->assertTrue($user->can('finance.post'));
        $this->assertFalse($user->can('audit.view'));
    }

    public function test_sync_removes_stale_sso_roles_but_keeps_manual_ones(): void
    {
        $user = User::factory()->sso('sub-123')->create();
        $user->assignRole(SystemRole::Hr); // manual
        $user->assignRole(SystemRole::Auditor, null, RoleSource::Sso); // stale
        SsoGroupMapping::create(['group' => 'onse-finance', 'role_id' => Role::findByName(SystemRole::Finance)->id]);
        $this->fakeIdentity(['groups' => ['onse-finance']]);

        $this->ssoCallback();

        $names = $user->roleAssignments()->with('role')->get()->map(fn ($a) => $a->role->name.':'.$a->source->value)->sort()->values()->all();
        $this->assertSame(['finance:sso', 'hr:manual'], $names);
        $this->assertDatabaseHas('activity_log', ['event' => 'roles_changed', 'subject_id' => $user->id]);
    }

    public function test_group_sync_can_be_disabled(): void
    {
        $user = User::factory()->sso('sub-123')->create();
        $user->assignRole(SystemRole::Auditor, null, RoleSource::Sso);
        $this->fakeIdentity(['groups' => []]);
        config(['onse.authentik.group_sync' => false]);

        $this->ssoCallback();

        $this->assertSame(1, $user->roleAssignments()->count());
    }

    public function test_provider_error_parameter_is_handled(): void
    {
        $this->get(route('auth.authentik.callback', ['error' => 'access_denied']))
            ->assertRedirect(route('login'))
            ->assertSessionHas('error');
    }

    public function test_invalid_state_is_handled(): void
    {
        $provider = Mockery::mock(AbstractProvider::class);
        $provider->shouldReceive('setScopes')->andReturnSelf();
        $provider->shouldReceive('user')->andThrow(new InvalidStateException);
        Socialite::shouldReceive('driver')->with('authentik')->andReturn($provider);

        $this->ssoCallback()->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_authenticated_users_cannot_reach_the_sso_routes(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('auth.authentik.redirect'))
            ->assertRedirect();
    }

    public function test_logout_ends_the_authentik_session_when_configured(): void
    {
        config(['onse.authentik.logout_url' => 'https://auth.example.test/application/o/onse/end-session/']);
        $this->fakeIdentity();
        $this->ssoCallback();

        $this->post(route('logout'), [], ['X-Inertia' => 'true'])
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', 'https://auth.example.test/application/o/onse/end-session/');

        $this->assertGuest();
    }

    public function test_logout_of_a_password_session_stays_local(): void
    {
        config(['onse.authentik.logout_url' => 'https://auth.example.test/end-session/']);
        $this->actingAs(User::factory()->create());

        $this->post(route('logout'))->assertRedirect('/');
    }

    public function test_by_default_unverified_emails_never_link_to_existing_accounts(): void
    {
        $owner = User::factory()->sso()->create(); // keep an owner around
        $seeded = User::factory()->owner()->create(['email' => 'ceo@example.com', 'password' => null]);
        $this->fakeIdentity(['email' => 'ceo@example.com', 'email_verified' => false]);

        $this->ssoCallback()->assertRedirect(route('login'))->assertSessionHas('error');

        $this->assertGuest();
        $this->assertNull($seeded->fresh()->authentik_sub);
        $this->assertNotNull($owner->fresh());
    }
}
