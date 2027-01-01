<?php

/*
|--------------------------------------------------------------------------
| onse-ops application settings
|--------------------------------------------------------------------------
|
| Everything here is environment-driven so a deployment can switch between
| "local passwords", "Authentik SSO" or both without code changes.
|
*/

$csv = fn (mixed $value): array => is_string($value) ? array_values(array_filter(array_map(
    fn (string $item) => strtolower(trim($item)),
    explode(',', $value),
))) : [];

return [

    // Release this instance runs (the image's tag, e.g. v1.2.0); "dev" when
    // built from a checkout.
    'version' => env('APP_VERSION', 'dev'),

    // What this instance is installed as (App\Modules\Edition): default modules,
    // chart of accounts, P&L lines and roles. Can't be changed afterwards.
    'edition' => env('ONSE_EDITION') ?: 'business',

    // Name in the browser tab; empty = the one the frontend was built with.
    // Not app.name: its default can't change, sessions and cache keys use it.
    'name' => env('APP_NAME'),

    // qpdf stamps signatures into uploaded PDFs (signature boxes); without
    // it, uploads are signed on a certificate page only.
    'qpdf' => env('QPDF_BINARY', 'qpdf'),

    // Bearer token that unlocks the version and checks on GET /health
    // (monitors, the hosted control plane). Empty: the status only.
    'health_token' => env('HEALTH_TOKEN'),

    // Key for the payout-details seal (App\People\PayoutSeal). Empty: derived
    // from APP_KEY. Changing it invalidates every seal (re-approve details).
    'payout_seal_key' => env('PAYOUT_SEAL_KEY'),

    // Owners may approve their own payout details. Off: only when no other
    // active user could approve them (a one-person company).
    'payout_self_approval' => (bool) env('PAYOUT_SELF_APPROVAL', false),

    'auth' => [
        // Email + password (and passkeys). When false, only SSO can log in,
        // except for the break-glass emails below.
        'local_enabled' => (bool) env('AUTH_LOCAL_ENABLED', true),

        // Accounts that may always use the password form, even with local
        // login disabled — a way back in if the identity provider is down.
        'break_glass_emails' => $csv(env('AUTH_BREAK_GLASS_EMAILS')),
    ],

    'authentik' => [
        'enabled' => (bool) env('AUTHENTIK_ENABLED', false),

        // Button text on the login page.
        'label' => env('AUTHENTIK_LABEL', 'Authentik'),

        // Create a local user on first SSO login when no user matches.
        'auto_provision' => (bool) env('AUTHENTIK_AUTO_PROVISION', true),

        // Role (by name) given to auto-provisioned users. Empty = none,
        // unset = the edition's (Edition::ssoDefaultRole).
        'default_role' => env('AUTHENTIK_DEFAULT_ROLE'),

        // Re-sync roles from Authentik groups on every login.
        'group_sync' => (bool) env('AUTHENTIK_GROUP_SYNC', true),

        // Only link an existing account by email when the IdP asserts
        // `email_verified: true`. Without it, anyone who can get an Authentik
        // account with a matching email (self-enrolment, an edited profile)
        // would take over that user — including the seeded owner. Turn off
        // only if your Authentik never lets users choose their own email.
        'require_verified_email' => (bool) env('AUTHENTIK_REQUIRE_VERIFIED_EMAIL', true),

        // Optional RP-initiated logout, e.g.
        // https://auth.example.com/application/o/onse-ops/end-session/
        'logout_url' => env('AUTHENTIK_LOGOUT_URL'),

        'scopes' => ['openid', 'profile', 'email'],
    ],

    'locales' => [
        'en' => 'English',
        'uk' => 'Українська',
        'ru' => 'Русский',
        'pt' => 'Português',
    ],

    // Seeded owner account (see AdminUserSeeder).
    'admin' => [
        'email' => env('ADMIN_EMAIL'),
        'name' => env('ADMIN_NAME', 'Owner'),
        'password' => env('ADMIN_PASSWORD'),
    ],

    'seed_demo_data' => (bool) env('SEED_DEMO_DATA', false),

    // Public demo instance (docs/demo.md): seeds demo data even in production,
    // resets every night, lists the demo accounts on the login page and refuses
    // changes that would lock others out or store files (App\Http\Middleware\DemoGuard).
    // Never turn it on for real books.
    'demo' => (bool) env('DEMO_MODE', false),

];
