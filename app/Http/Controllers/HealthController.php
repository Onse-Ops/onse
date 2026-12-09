<?php

namespace App\Http\Controllers;

use App\Support\Health\HealthCheck;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /health — 200 when every check passes, else 503. Anyone sees the
 * status; the version and the checks need `Authorization: Bearer
 * <HEALTH_TOKEN>` (set the variable to enable them).
 */
class HealthController
{
    public function __invoke(Request $request, HealthCheck $health): JsonResponse
    {
        $result = $health->run();
        $body = ['status' => $result['ok'] ? 'ok' : 'failing'];

        $token = config('onse.health_token');

        if (is_string($token) && $token !== '' && is_string($request->bearerToken())
            && hash_equals($token, $request->bearerToken())) {
            $body['version'] = config('onse.version');
            $body['checks'] = $result['checks'];
        }

        return response()->json($body, $result['ok'] ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
