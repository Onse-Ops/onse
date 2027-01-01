<?php

namespace App\Mcp\Support;

use App\Enums\AccountType;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\MoneyAccount;
use App\Models\Person;
use App\Models\User;
use App\People\PeopleAccess;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Turns what a document says ("HOLD", "Revolut EUR", "6400", "Figma",
 * "jane@acme.com") into records the user may use. Ids always work too.
 */
final class Resolve
{
    public static function entity(User $user, mixed $ref, Permission $permission, string $field = 'entity'): Entity
    {
        if (! is_scalar($ref) || trim((string) $ref) === '') {
            throw new LedgerException(__('Name the entity (code, name or id).'), $field);
        }
        $ref = trim((string) $ref);
        $q = fn () => Entity::query()->accessibleBy($user, $permission);
        $entity = $q()->where('code', mb_strtoupper($ref))->first()
            ?? $q()->whereRaw('lower(name) = ?', [mb_strtolower($ref)])->first()
            ?? (ctype_digit($ref) ? $q()->whereKey((int) $ref)->first() : null);

        if ($entity === null) {
            // Same answer for unknown and inaccessible entities: no probing.
            throw new LedgerException(__('No entity “:ref”.', ['ref' => $ref]), $field);
        }

        return $entity;
    }

    public static function moneyAccount(Entity $entity, mixed $ref, string $field = 'account'): MoneyAccount
    {
        $ref = is_scalar($ref) ? trim((string) $ref) : '';
        // A blank reference must not match an account with a blank identifier.
        if ($ref === '') {
            throw new LedgerException(__('Name the account (name, IBAN or id).'), $field);
        }
        $q = fn () => MoneyAccount::query()->active()->with('glAccount')->where('entity_id', $entity->id);
        $account = (ctype_digit($ref) ? $q()->whereKey((int) $ref)->first() : null)
            ?? $q()->whereRaw('lower(name) = ?', [mb_strtolower($ref)])->first()
            ?? $q()->where('identifier', $ref)->first();
        if ($account === null) {
            throw new LedgerException(__('No account “:ref” in :entity.', ['ref' => $ref, 'entity' => $entity->code]), $field);
        }

        return $account;
    }

    /** A category account by code ("6400"), exact name or id. */
    public static function category(Entity $entity, mixed $ref, AccountType $type, string $field = 'category', bool $refunds = false): GlAccount
    {
        $ref = trim((string) $ref);
        $q = fn () => GlAccount::query()->categories($type, $refunds)->where('entity_id', $entity->id);
        $account = $q()->where('code', $ref)->first()
            ?? $q()->whereRaw('lower(name) = ?', [mb_strtolower($ref)])->first()
            ?? (ctype_digit($ref) ? $q()->whereKey((int) $ref)->first() : null);
        if ($account === null) {
            throw new LedgerException($type === AccountType::Expense
                ? __('No expense category “:ref” in :entity (see list-chart).', ['ref' => $ref, 'entity' => $entity->code])
                : __('No income category “:ref” in :entity (see list-chart).', ['ref' => $ref, 'entity' => $entity->code]), $field);
        }

        return $account;
    }

    /** Any postable account of the entity (manual journals). */
    public static function glAccount(Entity $entity, mixed $ref, string $field = 'account'): GlAccount
    {
        $ref = trim((string) $ref);
        $q = fn () => GlAccount::query()->where('entity_id', $entity->id)->where('is_postable', true)->where('is_active', true);
        $account = $q()->where('code', $ref)->first() ?? $q()->whereRaw('lower(name) = ?', [mb_strtolower($ref)])->first();
        if ($account === null) {
            throw new LedgerException(__('No account “:ref” in :entity (see list-chart).', ['ref' => $ref, 'entity' => $entity->code]), $field);
        }

        return $account;
    }

    /**
     * A counterparty by name or id; with $create, a missing name is added
     * as a vendor (needs finance.post somewhere, like the web form).
     */
    public static function counterparty(User $user, mixed $ref, bool $create = false, string $field = 'counterparty'): ?Counterparty
    {
        if ($ref === null || trim((string) $ref) === '') {
            return null;
        }
        $ref = trim((string) $ref);
        $found = (ctype_digit($ref) ? Counterparty::query()->whereKey((int) $ref)->first() : null)
            ?? Counterparty::query()->whereRaw('lower(name) = ?', [mb_strtolower($ref)])->first();
        if ($found !== null) {
            return $found;
        }
        if (! $create) {
            throw new LedgerException(__('No counterparty “:ref” (or pass create_missing_counterparties).', ['ref' => $ref]), $field);
        }
        if (! $user->access()->canAnywhere(Permission::FinancePost)) {
            throw new AuthorizationException;
        }

        return Counterparty::query()->create(['name' => mb_substr($ref, 0, 255), 'kind' => 'vendor']);
    }

    /** A person the user may see, by email, exact legal/preferred name or id. */
    public static function person(User $user, mixed $ref, Permission $permission = Permission::PeopleView, string $field = 'person'): Person
    {
        $ref = is_scalar($ref) ? trim((string) $ref) : '';
        // A blank reference must not match someone with a blank preferred name.
        if ($ref === '') {
            throw new LedgerException(__('Name the person (email, name or id).'), $field);
        }
        $q = fn () => Person::query()->whereNull('archived_at')->visibleTo($user, $permission);
        $person = (str_contains($ref, '@') ? $q()->whereRaw('lower(email) = ?', [mb_strtolower($ref)])->first() : null)
            ?? (ctype_digit($ref) ? $q()->whereKey((int) $ref)->first() : null);
        if ($person === null) {
            $matches = $q()->where(fn ($w) => $w->whereRaw('lower(legal_name) = ?', [mb_strtolower($ref)])->orWhereRaw('lower(preferred_name) = ?', [mb_strtolower($ref)]))->limit(2)->get();
            if ($matches->count() > 1) {
                throw new LedgerException(__('Several people are called “:ref”: use their email or id.', ['ref' => $ref]), $field);
            }
            $person = $matches->first();
        }
        if ($person === null || ! PeopleAccess::can($user, $person, $permission)) {
            throw new LedgerException(__('No person “:ref” you can see.', ['ref' => $ref]), $field);
        }

        return $person;
    }
}
