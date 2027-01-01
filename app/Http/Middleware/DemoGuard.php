<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * On a public demo instance (DEMO_MODE=true), refuse the few changes that
 * would lock other visitors out, hand out working credentials, or store
 * uploaded files. Everything else (books, invoices, payroll…) stays usable:
 * the nightly `demo:reset` puts the data back.
 */
class DemoGuard
{
    /** Route names refused in demo mode (any method other than GET/HEAD). */
    public const BLOCKED = [
        // Shared demo accounts: their sign-in must keep working for everyone.
        'profile.update',
        'user-password.update',
        'password.email',
        'password.update',
        'two-factor.enable',
        'two-factor.confirm',
        'two-factor.disable',
        'two-factor.regenerate-recovery-codes',
        'passkey.store',
        'passkey.destroy',
        // Users, roles and SSO mappings.
        'admin.users.store',
        'admin.users.update',
        'admin.users.password-link',
        'setup.books', 'setup.accounts', 'setup.crypto', 'setup.people', 'setup.finish',
        'admin.roles.store',
        'admin.roles.update',
        'admin.roles.destroy',
        'admin.sso-mappings.store',
        'admin.sso-mappings.destroy',
        // Would take screens away from everyone else trying it.
        'modules.update',
        // Tokens for the API and MCP.
        'api-tokens.store',
        'admin.integrations.store',
        'admin.integrations.update',
        'admin.integrations.rotate',
        // File uploads.
        'holding.entities.logo.update',
        'holding.entities.documents.store',
        'finance.counterparties.documents.store',
        'persons.documents.store',
        'finance.transactions.attachments.store',
        'payroll.lines.invoice.store',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('onse.demo') || $request->isMethodSafe()
            || ! in_array($request->route()?->getName(), self::BLOCKED, true)) {
            return $next($request);
        }

        $message = __('This is turned off in the demo.');
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => $message], 403);
        }
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return back(303);
    }
}
