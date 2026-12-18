<?php

namespace App\Counterparties;

use App\Enums\Permission;
use App\Models\CounterpartyDocument;
use App\Models\User;

/**
 * Who sees and handles a counterparty's papers. A file belongs to one of our
 * companies (its side of the contract), and access follows that company:
 * - read: finance.view or agreements.manage there;
 * - upload, edit, remove: finance.post or agreements.manage there.
 * The counterparty itself is holding-wide; its files are not.
 */
final class CounterpartyDocumentAccess
{
    public const READ = [Permission::FinanceView, Permission::AgreementsManage];

    public const WRITE = [Permission::FinancePost, Permission::AgreementsManage];

    public static function canView(User $user, CounterpartyDocument $document): bool
    {
        return self::holdsAny($user, self::READ, $document->entity_id);
    }

    /**
     * A copy filed from a signed agreement is the agreement's record: finance
     * reads it, but only agreement managers rename or remove it.
     */
    public static function canManage(User $user, CounterpartyDocument $document): bool
    {
        if ($document->agreement_id !== null) {
            return $user->access()->can(Permission::AgreementsManage, $document->entity_id);
        }

        return self::canManageFor($user, $document->entity_id);
    }

    public static function canManageFor(User $user, int $entityId): bool
    {
        return self::holdsAny($user, self::WRITE, $entityId);
    }

    /** Whether the counterparty page is open to the user at all. */
    public static function canOpenCounterparties(User $user): bool
    {
        foreach (self::READ as $permission) {
            if ($user->access()->canAnywhere($permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Companies whose files the user may read (null = all).
     *
     * @param  list<Permission>  $permissions
     * @return list<int>|null
     */
    public static function entityIds(User $user, array $permissions = self::READ): ?array
    {
        $ids = [];
        foreach ($permissions as $permission) {
            $some = $user->access()->entityIdsWith($permission);
            if ($some === null) {
                return null;
            }
            $ids = [...$ids, ...$some];
        }

        return array_values(array_unique($ids));
    }

    /** @param list<Permission> $permissions */
    private static function holdsAny(User $user, array $permissions, int $entityId): bool
    {
        foreach ($permissions as $permission) {
            if ($user->access()->can($permission, $entityId)) {
                return true;
            }
        }

        return false;
    }
}
