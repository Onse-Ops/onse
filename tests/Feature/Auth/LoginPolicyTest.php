<?php

namespace Tests\Feature\Auth;

use App\Auth\AuthSettings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Laravel\Passkeys\Passkey;
use Laravel\Passkeys\Passkeys;
use Tests\TestCase;

class LoginPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function enableSso(): void
    {
        config([
            'onse.authentik.enabled' => true,
            'services.authentik.base_url' => 'https://auth.example.test',
            'services.authentik.client_id' => 'client',
            'services.authentik.client_secret' => 'secret',
        ]);
    }

    public function test_login_page_offers_only_passwords_without_sso(): void
    {
        $this->get(route('login'))->assertInertia(fn ($page) => $page
            ->component('auth/login')
            ->where('localLogin', 'enabled')
            ->where('sso', null));
    }

    public function test_login_page_offers_sso_when_enabled(): void
    {
        $this->enableSso();
        config(['onse.authentik.label' => 'Company SSO']);

        $this->get(route('login'))->assertInertia(fn ($page) => $page
            ->where('sso.label', 'Company SSO')
            ->where('sso.url', route('auth.authentik.redirect')));
    }

    public function test_local_login_cannot_be_disabled_without_sso(): void
    {
        config(['onse.auth.local_enabled' => false]);

        $this->assertTrue(AuthSettings::localEnabled());
    }

    public function test_password_login_is_refused_when_local_login_is_disabled(): void
    {
        $this->enableSso();
        config(['onse.auth.local_enabled' => false]);
        $user = User::factory()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->get(route('login'))->assertInertia(fn ($page) => $page->where('localLogin', 'disabled'));
    }

    public function test_break_glass_emails_can_still_use_passwords(): void
    {
        $this->enableSso();
        config(['onse.auth.local_enabled' => false, 'onse.auth.break_glass_emails' => ['root@example.com']]);
        $user = User::factory()->create(['email' => 'root@example.com']);

        $this->get(route('login'))->assertInertia(fn ($page) => $page->where('localLogin', 'break_glass'));

        $this->post(route('login.store'), ['email' => 'ROOT@example.com', 'password' => 'password']);

        $this->assertAuthenticatedAs($user);
    }

    public function test_deactivated_user_cannot_log_in_with_password(): void
    {
        $user = User::factory()->inactive()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_sso_only_user_cannot_log_in_with_a_password(): void
    {
        $user = User::factory()->sso()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => ''])
            ->assertSessionHasErrors();
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'anything'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_user_deactivated_mid_session_is_signed_out(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('dashboard'))->assertOk();

        $user->update(['is_active' => false]);

        $this->get(route('dashboard'))->assertRedirect(route('login'))->assertSessionHas('error');
        $this->assertGuest();
    }

    public function test_login_and_failed_login_are_audited(): void
    {
        $user = User::factory()->create();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'wrong']);
        $this->assertDatabaseHas('activity_log', ['event' => 'login_failed', 'log_name' => 'auth']);

        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
        $this->assertDatabaseHas('activity_log', ['event' => 'login', 'causer_id' => $user->id]);
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_registration_is_not_available(): void
    {
        $this->get('/register')->assertNotFound();
    }

    public function test_sso_only_users_skip_password_confirmation_on_security_page(): void
    {
        $user = User::factory()->sso()->create();

        $this->actingAs($user)->get(route('security.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('managedBySso', true));

        $this->actingAs($user)->put(route('user-password.update'), [
            'current_password' => '', 'password' => 'new-password-123', 'password_confirmation' => 'new-password-123',
        ])->assertStatus(302); // validation fails before the controller
        $this->assertNull($user->fresh()->password);
    }

    public function test_passkey_login_follows_the_same_rules(): void
    {
        $passkeyFor = function (User $user): Passkey {
            $passkey = new Passkey;
            $passkey->setRelation('user', $user);

            return $passkey;
        };

        $this->assertTrue(Passkeys::allowsLogin(new Request, $passkeyFor(User::factory()->create())));
        $this->assertFalse(Passkeys::allowsLogin(new Request, $passkeyFor(User::factory()->inactive()->create())));

        $this->enableSso();
        config(['onse.auth.local_enabled' => false]);
        $this->assertFalse(Passkeys::allowsLogin(new Request, $passkeyFor(User::factory()->create())));
    }

    public function test_password_links_are_only_offered_to_users_who_can_use_them(): void
    {
        $this->enableSso();
        config(['onse.auth.local_enabled' => false, 'onse.auth.break_glass_emails' => ['root@example.com']]);
        $owner = User::factory()->owner()->create(['email' => 'root@example.com']);
        $bob = User::factory()->create(['email' => 'bob@example.com']);

        $this->actingAs($owner)->get(route('admin.users.edit', $bob))
            ->assertInertia(fn ($page) => $page->where('canSendPasswordLink', false));
        $this->actingAs($owner)->post(route('admin.users.password-link', $bob))->assertNotFound();

        $this->actingAs($owner)->get(route('admin.users.edit', $owner))
            ->assertInertia(fn ($page) => $page->where('canSendPasswordLink', true));
    }
}
