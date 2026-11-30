<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Safe to run on every deploy: every seeder is idempotent.
     */
    public function run(): void
    {
        $this->call([RoleSeeder::class, CurrencySeeder::class, AdminUserSeeder::class]);

        if (config('onse.seed_demo_data') && ! app()->isProduction()) {
            $this->call(DemoSeeder::class);
        }
    }
}
