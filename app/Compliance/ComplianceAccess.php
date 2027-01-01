<?php

namespace App\Compliance;

use App\Enums\Permission;
use App\Enums\PersonDocumentType;
use App\Models\Entity;
use App\Models\Person;
use App\Models\PersonDocument;
use App\Models\User;
use App\People\PeopleAccess;

/**
 * Who may see and handle a person's documents. The one place that decides,
 * for the person page, the portal and the Compliance tab alike:
 *
 * - the person: sees all of their own, uploads, removes unverified ones
 *   they uploaded themselves;
 * - people.manage (HR) for the person: identity and address papers, as
 *   before, but never money documents or files kept for one company;
 * - compliance.view in a company where the person is an officer or
 *   beneficial owner: their general papers plus those filed for that
 *   company; compliance.manage there uploads, verifies and removes them.
 *
 * Nobody verifies their own documents.
 */
final class ComplianceAccess
{
    public static function canViewCompany(User $user, Entity|int $entity): bool
    {
        return $user->access()->can(Permission::ComplianceView, $entity);
    }

    public static function canManageCompany(User $user, Entity|int $entity): bool
    {
        return $user->access()->can(Permission::ComplianceManage, $entity);
    }

    public static function canViewDocument(User $user, PersonDocument $document): bool
    {
        $person = $document->person;
        if (PeopleAccess::isSelf($user, $person)) {
            return true;
        }
        if (! $document->isComplianceOnly() && PeopleAccess::can($user, $person, Permission::PeopleManage)) {
            return true;
        }

        return self::throughCompliance($user, $person, $document->entity_id, Permission::ComplianceView);
    }

    /**
     * A login opens all documents of its person. Whether $actor, who is about
     * to give them one or take it over, may see the compliance-only ones too.
     * Asks for what was granted, also while the module is off.
     */
    public static function mayOpenTo(User $actor, Person $person): bool
    {
        $access = $actor->access();
        if ($access->granted(Permission::ComplianceView)) {
            return true;
        }

        return $person->documents()->get()->filter(fn (PersonDocument $d) => $d->isComplianceOnly())
            ->every(fn (PersonDocument $d) => collect($d->entity_id !== null ? [$d->entity_id] : self::parties()->entityIdsOf($person->id))
                ->contains(fn (int $id) => $access->granted(Permission::ComplianceView, $id)));
    }

    /** Upload a document of this type for the person, optionally filed for one company. */
    public static function canUpload(User $user, Person $person, PersonDocumentType $type, ?int $entityId): bool
    {
        if ($entityId !== null && ! self::parties()->isParty($person->id, $entityId)) {
            return false; // a company file only for someone that company must know
        }
        if (PeopleAccess::isSelf($user, $person)) {
            return true;
        }
        if ($entityId === null && ! $type->isFinancial() && PeopleAccess::can($user, $person, Permission::PeopleManage)) {
            return true;
        }

        return self::throughCompliance($user, $person, $entityId, Permission::ComplianceManage);
    }

    /**
     * Document types this user may upload for the person without filing
     * them for a company (the person page and the portal).
     *
     * @return list<array{value: string, label: string}>
     */
    public static function uploadableTypes(User $user, Person $person): array
    {
        return array_values(array_filter(
            PersonDocumentType::options(),
            fn (array $o) => self::canUpload($user, $person, PersonDocumentType::from($o['value']), null),
        ));
    }

    /** Verify, or remove, someone's document. */
    public static function canManageDocument(User $user, PersonDocument $document): bool
    {
        $person = $document->person;
        if (PeopleAccess::isSelf($user, $person)) {
            return false;
        }
        if (! $document->isComplianceOnly() && PeopleAccess::can($user, $person, Permission::PeopleManage)) {
            return true;
        }

        return self::throughCompliance($user, $person, $document->entity_id, Permission::ComplianceManage);
    }

    /**
     * Managers remove documents; the person only unverified ones they
     * uploaded themselves (never what compliance or HR put on their file).
     */
    public static function canDelete(User $user, PersonDocument $document): bool
    {
        return self::canManageDocument($user, $document)
            || (PeopleAccess::isSelf($user, $document->person) && $document->verified_at === null && $document->uploaded_by_id === $user->id);
    }

    /** Sees at least some of the person's documents (the list on the person page). */
    public static function canViewSomeOf(User $user, Person $person): bool
    {
        return PeopleAccess::isSelf($user, $person)
            || PeopleAccess::can($user, $person, Permission::PeopleManage)
            || self::throughCompliance($user, $person, null, Permission::ComplianceView);
    }

    /**
     * A file kept for one company: the permission there. A general one: the
     * permission in any company where the person is a party.
     */
    private static function throughCompliance(User $user, Person $person, ?int $entityId, Permission $permission): bool
    {
        if ($entityId !== null) {
            return $user->access()->can($permission, $entityId);
        }

        $scope = $user->access()->entityIdsWith($permission);
        if ($scope === []) {
            return false;
        }
        $companies = self::parties()->entityIdsOf($person->id);

        return $scope === null ? $companies !== [] : array_intersect($companies, $scope) !== [];
    }

    private static function parties(): Parties
    {
        return app(Parties::class);
    }
}
