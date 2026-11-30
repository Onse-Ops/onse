<?php

namespace Tests\Feature;

use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk();
    }

    public function test_dashboard_shows_only_what_the_user_may_see()
    {
        [$a] = Entity::factory()->count(3)->create();
        $manager = $this->userWithRole(SystemRole::Manager, $a);

        $this->actingAs($manager)->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->where('stats.entities', 1)
            ->where('stats.users', null)
            ->has('myRoles', 1)
            ->where('auth.can', fn ($can) => $can['entities.view'] === true
                && $can['users.manage'] === false
                && $can['owner'] === false));

        $this->actingAs($this->owner())->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->where('stats.entities', 3)
            ->where('auth.can.owner', true));
    }

    public function test_shared_user_payload_hides_secrets()
    {
        $user = User::factory()->sso('secret-sub')->create();

        $this->actingAs($user)->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->missing('auth.user.authentik_sub')
            ->missing('auth.user.password')
            ->where('auth.ssoLinked', true));
    }
}
