<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Models\Entity;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

/**
 * Base for the app's MCP tools: the token's user, with the same RBAC and
 * entity scoping as the web app (PRD §11). Business errors come back as
 * tool errors the model can read.
 */
abstract class OnseTool extends Tool
{
    abstract protected function run(Request $request, User $user): Response;

    /**
     * Modules this tool belongs to: while one of them is off the assistant
     * neither sees nor can call it. None = core.
     *
     * @return list<Module>
     */
    public function modules(): array
    {
        return [];
    }

    public function shouldRegister(): bool
    {
        return array_all($this->modules(), Modules::on(...));
    }

    public function handle(Request $request): Response
    {
        $user = $request->user();
        if (! $user instanceof User || ! $user->is_active) {
            return Response::error(__('Not signed in.'));
        }

        try {
            return $this->run($request, $user);
        } catch (LedgerException $e) {
            return Response::error("{$e->field}: {$e->getMessage()}");
        } catch (ValidationException $e) {
            return Response::error(collect($e->errors())->map(fn ($m, $k) => "{$k}: ".implode(' ', $m))->implode("\n"));
        } catch (AuthorizationException) {
            return Response::error(__('You do not have access to this.'));
        }
    }

    /** An entity the user holds $permission in, by id or code. */
    protected function entity(User $user, mixed $ref, Permission $permission): Entity
    {
        if (! is_scalar($ref)) {
            throw new AuthorizationException;
        }
        // A code first (codes can be numeric), then an id.
        $query = fn () => Entity::query()->accessibleBy($user, $permission);
        $entity = $query()->where('code', mb_strtoupper((string) $ref))->first()
            ?? (ctype_digit((string) $ref) ? $query()->whereKey((int) $ref)->first() : null);
        if ($entity === null) {
            throw new AuthorizationException;
        }

        return $entity;
    }

    /** @param array<mixed> $data */
    protected function json(array $data): Response
    {
        return Response::json($data);
    }
}
