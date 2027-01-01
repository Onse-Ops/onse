<?php

namespace App\People;

use App\Models\Person;
use App\Models\PersonDocument;
use App\Modules\Module;
use App\Modules\Modules;

/**
 * What the profile wizard still needs from a person. Each item names the
 * wizard step that collects it.
 */
final class ProfileCompleteness
{
    /**
     * @return array{items: list<array{key: string, label: string, step: string, done: bool}>, done: int, total: int, complete: bool, completedAt: string|null}
     */
    public static function for(Person $person): array
    {
        $hasIdentity = $person->documents()->general()->get()->contains(
            fn (PersonDocument $d) => $d->type->provesIdentity() && ! $d->isExpired(),
        );
        $hasPayout = self::filled($person->payout_details) || self::filled($person->payout_pending);

        $items = [
            ['key' => 'date_of_birth', 'label' => __('Date of birth'), 'step' => 'personal', 'done' => filled($person->date_of_birth)],
            ['key' => 'phone', 'label' => __('Phone'), 'step' => 'personal', 'done' => filled($person->phone)],
            ['key' => 'citizenship', 'label' => __('Citizenship'), 'step' => 'tax', 'done' => filled($person->citizenship)],
            ['key' => 'tax_residency', 'label' => __('Tax residency'), 'step' => 'tax', 'done' => filled($person->tax_residency)],
            ['key' => 'tax_id', 'label' => __('Tax ID'), 'step' => 'tax', 'done' => filled($person->tax_id)],
            ['key' => 'address', 'label' => __('Address'), 'step' => 'tax', 'done' => filled($person->address)],
            ['key' => 'identity_document', 'label' => __('Passport or ID card'), 'step' => 'documents', 'done' => $hasIdentity],
            // Only asked of people we may pay.
            ...(Modules::on(Module::Employment) ? [['key' => 'payout', 'label' => __('Payout details'), 'step' => 'payout', 'done' => $hasPayout]] : []),
        ];
        $done = count(array_filter($items, fn (array $i) => $i['done']));

        return [
            'items' => $items,
            'done' => $done,
            'total' => count($items),
            'complete' => $done === count($items),
            'completedAt' => $person->profile_completed_at?->toIso8601String(),
        ];
    }

    /** @param  array<string, string|null>|null  $details */
    private static function filled(?array $details): bool
    {
        return $details !== null && array_filter($details, fn ($v) => is_string($v) && trim($v) !== '') !== [];
    }
}
