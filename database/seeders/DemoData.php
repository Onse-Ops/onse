<?php

namespace Database\Seeders;

use App\Enums\SystemRole;

/** Sample data of an edition (Edition::demoData), with accounts to sign in to. */
interface DemoData
{
    /** Password of every demo account (also shown on a demo instance's login page). */
    public const PASSWORD = 'password';

    /** @return list<array{email: string, role: SystemRole}> besides the owner */
    public static function accounts(): array;
}
