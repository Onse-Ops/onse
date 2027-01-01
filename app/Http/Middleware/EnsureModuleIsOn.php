<?php

namespace App\Http\Middleware;

use App\Modules\Module;
use App\Modules\Modules;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `module:payroll`: the route doesn't exist while the module is off, for
 * anyone. Permissions alone would not do: structure, commitments and
 * invoicing have none of their own.
 */
class EnsureModuleIsOn
{
    public function handle(Request $request, Closure $next, string $module): Response
    {
        abort_unless(Modules::on(Module::from($module)), 404);

        return $next($request);
    }
}
