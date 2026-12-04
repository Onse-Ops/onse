<?php

namespace Tests\Feature\Demo;

use App\Http\Middleware\DemoGuard;
use App\Models\Entity;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DemoModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_blocked_route_exists(): void
    {
        foreach (DemoGuard::BLOCKED as $name) {
            $this->assertTrue(Route::has($name), "Route {$name} is gone; update DemoGuard::BLOCKED");
        }
    }

    public function test_demo_refuses_changing_a_shared_password(): void
    {
        config(['onse.demo' => true]);
        $owner = $this->owner();
        $hash = $owner->password;

        $this->actingAs($owner)->from(route('security.edit'))
            ->put(route('user-password.update'), [
                'current_password' => 'password',
                'password' => 'new-Password-123',
                'password_confirmation' => 'new-Password-123',
            ])
            ->assertRedirect(route('security.edit'))
            ->assertInertiaFlash('toast', ['type' => 'error', 'message' => 'This is turned off in the demo.']);

        $this->assertSame($hash, $owner->fresh()->password);
    }

    public function test_demo_refuses_tokens_and_uploads(): void
    {
        config(['onse.demo' => true]);
        Storage::fake((string) config('filesystems.documents'));
        $owner = $this->owner();
        $entity = Entity::factory()->create();

        $this->actingAs($owner)->post(route('api-tokens.store'), ['name' => 'x'])->assertRedirect();
        $this->assertSame(0, $owner->tokens()->count());

        $this->actingAs($owner)->post(route('holding.entities.logo.update', $entity), [
            'logo' => UploadedFile::fake()->image('logo.png'),
        ])->assertRedirect();
        $this->assertNull($entity->fresh()->logo_path);

        $this->actingAs($owner)->postJson(route('api-tokens.store'), ['name' => 'x'])
            ->assertForbidden()->assertJson(['message' => 'This is turned off in the demo.']);
    }

    public function test_demo_keeps_everyday_work_and_the_guard_is_off_by_default(): void
    {
        $owner = $this->owner();

        config(['onse.demo' => true]);
        $this->actingAs($owner)->patch(route('locale.update'), ['locale' => 'pt'])->assertSessionHasNoErrors();
        $this->assertSame('pt', $owner->fresh()->locale);

        config(['onse.demo' => false]);
        $this->actingAs($owner)->patch(route('profile.update'), ['name' => 'Renamed', 'email' => $owner->email]);
        $this->assertSame('Renamed', $owner->fresh()->name);
    }

    public function test_login_page_lists_demo_accounts_only_in_demo(): void
    {
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
            ->where('demo', false)
            ->where('demoAccounts', null));

        config(['onse.demo' => true, 'onse.admin.email' => 'admin@example.com', 'onse.admin.password' => 'password']);
        $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
            ->where('demo', true)
            ->where('canResetPassword', false)
            ->has('demoAccounts', 6)
            ->where('demoAccounts.0', ['email' => 'admin@example.com', 'password' => 'password', 'role' => 'Owner'])
            ->where('demoAccounts.3.email', 'manager@example.com'));
    }

    public function test_demo_accounts_sign_in_after_seeding(): void
    {
        config(['onse.seed_demo_data' => true, 'onse.admin.email' => 'admin@example.com', 'onse.admin.password' => 'password']);
        $this->seed(DatabaseSeeder::class);

        $this->post(route('login.store'), ['email' => 'finance@example.com', 'password' => 'password'])
            ->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticated();
        $this->assertTrue(Hash::check('password', auth()->user()->password));
    }

    public function test_demo_data_is_seeded_in_production_only_on_a_demo_instance(): void
    {
        // db:seed would ask for --force in production; run the seeder itself.
        $this->app['env'] = 'production';
        config(['onse.seed_demo_data' => true]);
        $seed = fn () => $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->__invoke();

        $seed();
        $this->assertDatabaseHas('roles', ['name' => 'owner']);
        $this->assertDatabaseCount('entities', 0);

        config(['onse.demo' => true]);
        $seed();
        $this->assertDatabaseHas('entities', ['code' => 'HOLD']);
    }

    public function test_reset_refuses_outside_demo_mode(): void
    {
        $this->artisan('demo:reset')->assertFailed();
    }
}
