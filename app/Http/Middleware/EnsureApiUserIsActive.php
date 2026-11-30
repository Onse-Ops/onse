<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Token requests (MCP): a deactivated user's tokens stop working at once.
 * Checked against the database, not the resolved user object.
 */
class EnsureApiUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof User || $user->isIntegration() || ! $user->tokenCan('mcp') || ! User::query()->whereKey($user->id)->where('is_active', true)->exists()) {
            return response()->json(['message' => __('Not signed in.')], 401);
        }

        return $next($request);
    }
}
