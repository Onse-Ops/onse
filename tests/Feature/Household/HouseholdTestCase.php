<?php

namespace Tests\Feature\Household;

use App\Enums\SystemRole;
use App\Models\Entity;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use PHPUnit\Framework\Attributes\AfterClass;
use PHPUnit\Framework\Attributes\BeforeClass;
use Tests\TestCase;

/**
 * Tests on an instance installed as a household: the database is built from
 * nothing with ONSE_EDITION=household, as a real install does it, and the
 * next class gets a business one again.
 */
abstract class HouseholdTestCase extends TestCase
{
    use RefreshDatabase;

    #[BeforeClass]
    #[AfterClass]
    public static function buildTheDatabaseAnew(): void
    {
        RefreshDatabaseState::$migrated = false;
        RefreshDatabaseState::$inMemoryConnections = [];
    }

    /** From the environment, before anything starts: the wording is read then. */
    public function createApplication()
    {
        $before = $_SERVER['ONSE_EDITION'] ?? null;
        $_SERVER['ONSE_EDITION'] = 'household';
        try {
            return parent::createApplication();
        } finally {
            if ($before === null) {
                unset($_SERVER['ONSE_EDITION']);
            } else {
                $_SERVER['ONSE_EDITION'] = $before;
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['onse.admin.email' => 'owner@example.com', 'onse.admin.password' => 'password']);
        $this->seed(DatabaseSeeder::class);
    }

    protected function books(string $code = 'HOME'): Entity
    {
        return Entity::factory()->create(['code' => $code, 'functional_currency' => 'EUR']);
    }

    protected function family(SystemRole $role, ?Entity $books = null): User
    {
        $user = User::factory()->create();
        $user->assignRole($role, $books);

        return $user;
    }

    protected function theOwner(): User
    {
        return User::query()->where('email', 'owner@example.com')->sole();
    }
}
