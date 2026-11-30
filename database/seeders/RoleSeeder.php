<?php

namespace Database\Seeders;

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Creates the system roles. Idempotent: an existing role keeps whatever
 * permissions an admin has given it since.
 */
class RoleSeeder extends Seeder
{
    public function run(): void
    {
        foreach (SystemRole::cases() as $systemRole) {
            $role = Role::query()->firstOrNew(['name' => $systemRole->value]);

            if ($role->exists) {
                $role->forceFill(['is_system' => true])->save();

                continue;
            }

            $role->forceFill([
                'label' => $systemRole->label(),
                'description' => $systemRole->description(),
                'is_system' => true,
            ])->save();

            $role->syncPermissions(array_map(fn (Permission $p) => $p->value, $systemRole->defaultPermissions()));
        }
    }
}
