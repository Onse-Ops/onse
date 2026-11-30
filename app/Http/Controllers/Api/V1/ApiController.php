<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\Money;
use App\Mcp\Support\Resolve;
use App\Models\Entity;
use App\Models\Integration;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;

/** Base of the REST API: the integration and its service user. */
abstract class ApiController extends Controller
{
    protected function integration(Request $request): Integration
    {
        $integration = $request->attributes->get('integration');
        abort_unless($integration instanceof Integration, 401);

        return $integration;
    }

    protected function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }

    /**
     * Entity ids for an optional ?entity= (code, name or id), else all the
     * integration may see with $permission.
     *
     * @return list<int>
     */
    protected function entityIds(Request $request, Permission $permission): array
    {
        $user = $this->actor($request);
        if ($request->filled('entity')) {
            return [Resolve::entity($user, $request->input('entity'), $permission)->id];
        }

        return array_values(Entity::query()->accessibleBy($user, $permission)->orderBy('id')->get(['id'])->map(fn (Entity $e): int => $e->id)->all());
    }

    protected static function num(mixed $value): string
    {
        return Money::str(BigDecimal::of((string) $value));
    }
}
