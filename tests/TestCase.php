<?php

namespace Tests;

use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /**
     * System roles and currencies exist in every test database (with
     * RefreshDatabase). Demo data and the admin are off in phpunit.xml.
     */
    protected bool $seed = true;

    protected string $seeder = DatabaseSeeder::class;

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    protected function owner(): User
    {
        return User::factory()->owner()->create();
    }

    protected function userWithRole(SystemRole|string $role, ?Entity $entity = null): User
    {
        return User::factory()->withRole($role, $entity)->create();
    }
}
