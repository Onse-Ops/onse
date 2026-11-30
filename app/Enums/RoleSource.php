<?php

namespace App\Enums;

enum RoleSource: string
{
    /** Granted by an admin in the app; never touched by SSO sync. */
    case Manual = 'manual';

    /** Derived from Authentik groups; replaced on every SSO login. */
    case Sso = 'sso';
}
