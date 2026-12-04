<?php

namespace Tests\Feature\Demo;

use App\Models\Entity;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Runs migrate:fresh itself, so no RefreshDatabase transaction around it. */
class DemoResetTest extends TestCase
{
    public function test_reset_wipes_data_and_files_and_seeds_the_demo_again(): void
    {
        config(['onse.demo' => true, 'onse.seed_demo_data' => true, 'onse.admin.email' => 'admin@example.com', 'onse.admin.password' => 'password']);
        $disk = Storage::fake((string) config('filesystems.documents'));
        $disk->put('entities/1/logo.png', 'x');
        $disk->put('stray.txt', 'x');

        $this->artisan('migrate')->assertSuccessful();
        // Later tests reuse the migrated Postgres database: put back the state
        // RefreshDatabase leaves (roles and currencies, no demo data).
        $this->beforeApplicationDestroyed(function () {
            config(['onse.demo' => false, 'onse.seed_demo_data' => false, 'onse.admin.email' => null]);
            $this->artisan('migrate:fresh', ['--seed' => true]);
        });
        User::factory()->create(['email' => 'visitor@example.org']);

        $this->artisan('demo:reset')->assertSuccessful();

        $this->assertDatabaseMissing('users', ['email' => 'visitor@example.org']);
        $this->assertDatabaseHas('users', ['email' => 'admin@example.com']);
        $this->assertTrue(Entity::query()->where('code', 'HOLD')->exists());
        $this->assertSame([], $disk->allFiles());
    }
}
