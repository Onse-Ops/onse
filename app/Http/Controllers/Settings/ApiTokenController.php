<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Personal access tokens for the MCP server (PRD §11). A token acts as its
 * user, with the same permissions; it is shown once.
 */
class ApiTokenController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('settings/api-tokens', [
            'tokens' => $user->tokens()->orderByDesc('id')->get()->map(fn (PersonalAccessToken $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'lastUsedAt' => $t->last_used_at?->toIso8601String(),
                'expiresAt' => $t->expires_at?->toIso8601String(),
                'createdAt' => $t->created_at?->toIso8601String(),
            ]),
            'mcpUrl' => url('/mcp'),
            'plainToken' => $request->session()->get('plain_token'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'expires_in_days' => ['required', 'integer', 'min:1', 'max:365'],
        ]);
        abort_if($user->tokens()->count() >= 20, 422, __('You have too many tokens. Revoke unused ones first.'));

        // Always expiring: a leaked token must not work forever.
        $token = $user->createToken($data['name'], ['mcp'], now()->addDays((int) $data['expires_in_days']));
        activity('auth')->causedBy($user)->performedOn($user)->event('api_token_created')->withProperties(['name' => $data['name']])->log('api_token_created');

        return back()->with('plain_token', $token->plainTextToken);
    }

    public function destroy(Request $request, int $token): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $deleted = $user->tokens()->whereKey($token)->delete();
        abort_if($deleted === 0, 404);
        activity('auth')->causedBy($user)->performedOn($user)->event('api_token_revoked')->withProperties(['token' => $token])->log('api_token_revoked');

        return back();
    }
}
