<?php

namespace Database\Seeders;

use App\Enums\Permission;
use App\Models\Role;
use App\Modules\Edition;
use Illuminate\Database\Seeder;

/**
 * Creates the system roles. Idempotent: an existing role keeps whatever
 * permissions an admin has given it since.
 */
class RoleSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Edition::current()->systemRoles() as $systemRole) {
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
