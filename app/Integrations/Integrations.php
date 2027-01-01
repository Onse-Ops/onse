<?php

namespace App\Integrations;

use App\Models\Entity;
use App\Models\Integration;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Sets up API integrations: a service user (cannot sign in, gets no mail),
 * its abilities and entity scope, and an expiring token shown once. Whoever
 * sets one up must hold every permission it hands out, in its entities.
 */
final class Integrations
{
    public const MAX_DAYS = 730;

    /**
     * @param  list<string>  $abilities
     * @param  list<int>|null  $entityIds  null = all entities
     * @return array{0: Integration, 1: string} the integration and its plain token
     */
    public function create(string $name, array $abilities, ?array $entityIds, int $days, User $by): array
    {
        [$abilities, $entityIds] = $this->checked($abilities, $entityIds, $by);

        return DB::transaction(function () use ($name, $abilities, $entityIds, $days, $by) {
            $user = new User;
            $user->forceFill([
                'name' => mb_substr($name, 0, 255),
                'email' => 'integration-'.Str::lower((string) Str::ulid()).'@integrations.invalid',
                'password' => null,
                'is_active' => true,
                'kind' => 'integration',
            ])->save();
            $integration = Integration::query()->create([
                'user_id' => $user->id, 'name' => $name, 'abilities' => $abilities,
                'entity_ids' => $entityIds, 'created_by' => $by->id,
            ]);
            $token = $this->issue($integration, $days);
            $this->audit($by, $integration, 'integration_created');

            return [$integration, $token];
        });
    }

    /**
     * @param  list<string>  $abilities
     * @param  list<int>|null  $entityIds
     */
    public function update(Integration $integration, string $name, array $abilities, ?array $entityIds, User $by): void
    {
        $this->assertActive($integration);
        [$abilities, $entityIds] = $this->checked($abilities, $entityIds, $by);
        DB::transaction(function () use ($integration, $name, $abilities, $entityIds, $by) {
            $integration->update(['name' => $name, 'abilities' => $abilities, 'entity_ids' => $entityIds]);
            $integration->user->forceFill(['name' => mb_substr($name, 0, 255)])->save();
            $this->audit($by, $integration, 'integration_updated');
        });
    }

    /** A new token; the old ones stop working at once. */
    public function rotate(Integration $integration, int $days, User $by): string
    {
        $this->assertActive($integration);
        // Rotating hands the current abilities out again: same rule as granting.
        $this->checked($integration->abilities, $integration->entityIds(), $by);

        return DB::transaction(function () use ($integration, $days, $by) {
            $integration->user->tokens()->delete();
            $token = $this->issue($integration, $days);
            $this->audit($by, $integration, 'integration_token_rotated');

            return $token;
        });
    }

    /** Permanently off: tokens deleted, service user deactivated (kept for history). */
    public function revoke(Integration $integration, User $by): void
    {
        DB::transaction(function () use ($integration, $by) {
            $integration->user->tokens()->delete();
            $integration->user->forceFill(['is_active' => false])->save();
            $integration->update(['revoked_at' => now()]);
            $this->audit($by, $integration, 'integration_revoked');
        });
    }

    private function issue(Integration $integration, int $days): string
    {
        $days = max(1, min(self::MAX_DAYS, $days));

        return $integration->user->createToken($integration->name, ['api'], now()->addDays($days))->plainTextToken;
    }

    /**
     * @param  list<string>  $abilities
     * @param  list<int>|null  $entityIds
     * @return array{0: list<string>, 1: list<int>|null}
     */
    private function checked(array $abilities, ?array $entityIds, User $by): array
    {
        $list = [];
        foreach ($abilities as $a) {
            $ability = IntegrationAbility::tryFrom((string) $a) ?? throw ValidationException::withMessages(['abilities' => __('Unknown ability.')]);
            $list[$ability->value] = $ability;
        }
        if ($list === []) {
            throw ValidationException::withMessages(['abilities' => __('Choose at least one thing the integration may do.')]);
        }
        if ($entityIds !== null) {
            $entityIds = array_values(array_unique(array_map('intval', $entityIds)));
            if ($entityIds === [] || Entity::query()->whereKey($entityIds)->count() !== count($entityIds)) {
                throw ValidationException::withMessages(['entity_ids' => __('Choose the entities, or all entities.')]);
            }
        }
        foreach ($list as $ability) {
            if ($ability->needsAllEntities() && $entityIds !== null) {
                throw ValidationException::withMessages(['abilities' => __('Exchange rates apply to the whole holding: choose all entities.')]);
            }
            foreach ($ability->permissions() as $permission) {
                // `granted`, not `can`: a permission whose module is off now
                // starts to work when it is turned on, so it must be held too.
                // A scoped integration never gets global-only permissions (UserAccess drops them).
                $held = match (true) {
                    $entityIds === null => $by->access()->granted($permission),
                    $permission->isGlobalOnly() => true,
                    default => collect($entityIds)->every(fn (int $id) => $by->access()->granted($permission, $id)),
                };
                if (! $held) {
                    throw ValidationException::withMessages(['abilities' => __('You can only hand out access you have yourself (:permission).', ['permission' => $permission->label()])]);
                }
            }
        }

        return [array_keys($list), $entityIds];
    }

    private function assertActive(Integration $integration): void
    {
        if ($integration->isRevoked()) {
            throw ValidationException::withMessages(['integration' => __('This integration is revoked.')]);
        }
    }

    private function audit(User $by, Integration $integration, string $event): void
    {
        activity('admin')->causedBy($by)->performedOn($integration)->event($event)
            ->withProperties(['name' => $integration->name, 'abilities' => $integration->abilities, 'entity_ids' => $integration->entity_ids])
            ->log($event);
    }
}
