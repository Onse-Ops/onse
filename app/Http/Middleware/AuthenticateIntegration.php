<?php

namespace App\Http\Middleware;

use App\Integrations\IntegrationAbility;
use App\Models\Integration;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * REST API (/api/v1): only an integration token (never a person's MCP token;
 * the api group has no session, so no browser login), of an active
 * integration. With parameters, the
 * integration needs at least one of those abilities.
 */
class AuthenticateIntegration
{
    public function handle(Request $request, Closure $next, string ...$abilities): Response
    {
        $user = $request->user();
        $integration = $user instanceof User && $user->isIntegration() && $user->tokenCan('api')
            // Re-read: a revoke must stop requests at once.
            ? Integration::query()->where('user_id', $user->id)->whereNull('revoked_at')->first()
            : null;
        if ($integration === null || ! User::query()->whereKey($user->id)->where('is_active', true)->exists()) {
            return response()->json(['message' => __('Not signed in.')], 401);
        }
        if ($abilities !== [] && ! collect($abilities)->contains(fn (string $a) => $integration->allows(IntegrationAbility::from($a)))) {
            return response()->json(['message' => __('This integration is not allowed to do this.')], 403);
        }
        $request->attributes->set('integration', $integration);

        return $next($request);
    }
}
