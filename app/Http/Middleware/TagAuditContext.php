<?php

namespace App\Http\Middleware;

use App\Audit\AuditTagger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every activity logged while handling one request shares a request id (so
 * the log can group "what this click changed") and records the channel:
 * web, api or mcp. Context travels into queued jobs the request dispatches.
 */
class TagAuditContext
{
    public function handle(Request $request, Closure $next, string $via = 'web'): Response
    {
        Context::addHidden(AuditTagger::CONTEXT_REQUEST, (string) Str::uuid());
        Context::addHidden(AuditTagger::CONTEXT_VIA, $via);

        return $next($request);
    }
}
