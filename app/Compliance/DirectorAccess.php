<?php

namespace App\Compliance;

use App\Enums\OfficerRole;
use App\Enums\Permission;
use App\Models\Entity;
use App\Models\EntityOfficer;
use App\Models\Person;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Active directors handle their company's compliance files (UserAccess),
 * so a director record with a login is a grant: only someone who already
 * holds compliance.manage in that company may create or widen one. Without
 * this, entities.manage could appoint themselves (or a colleague) and read
 * owners' source-of-funds papers.
 */
final class DirectorAccess
{
    /**
     * @param  array<string, mixed>  $data  validated officer fields (person_id, role, effective_from, effective_to)
     *
     * @throws ValidationException
     */
    public static function check(User $actor, Entity $entity, array $data, ?EntityOfficer $old = null): void
    {
        $to = $data['effective_to'] ?? null;
        $new = [
            'person_id' => (int) $data['person_id'],
            'role' => (string) $data['role'],
            'effective_from' => substr((string) $data['effective_from'], 0, 10),
            'effective_to' => is_string($to) && $to !== '' ? substr($to, 0, 10) : null,
        ];
        if (! self::grants($new)) {
            return;
        }
        if ($old !== null && ! self::widens($old, $new)) {
            return;
        }
        // `granted`, not `can`: with the compliance module off the record gives
        // nothing yet, but it would once the module is turned on.
        if (! $actor->access()->granted(Permission::ComplianceManage, $entity)) {
            throw ValidationException::withMessages(['person_id' => __('This person has a login: as a director they would handle the company\'s compliance files. Only someone who handles them may appoint a director with a login.')]);
        }
    }

    /** @param array{person_id: int, role: string, effective_from: string, effective_to: string|null} $record */
    private static function grants(array $record): bool
    {
        if ($record['role'] !== OfficerRole::Director->value || ! ComplianceSettings::directorsManage()) {
            return false;
        }

        return Person::query()->whereKey($record['person_id'])->whereNotNull('user_id')->exists();
    }

    /** @param array{person_id: int, role: string, effective_from: string, effective_to: string|null} $new */
    private static function widens(EntityOfficer $old, array $new): bool
    {
        $oldTo = $old->effective_to?->toDateString();
        $newTo = $new['effective_to'];

        return $old->person_id !== $new['person_id']
            || $old->role !== OfficerRole::Director
            || $new['effective_from'] < $old->effective_from->toDateString()
            || ($oldTo !== null && ($newTo === null || $newTo > $oldTo));
    }
}
