<?php

namespace App\Enums;

enum EngagementType: string
{
    case Employment = 'employment';
    case Contractor = 'contractor';
    case Advisor = 'advisor';
    case Director = 'director';

    public function label(): string
    {
        return match ($this) {
            self::Employment => __('Employment'),
            self::Contractor => __('Contractor (B2B)'),
            self::Advisor => __('Advisor'),
            self::Director => __('Director'),
        };
    }

    /** Payroll books contractors to contractor fees, everyone else to salaries. */
    public function expenseKey(): string
    {
        return $this === self::Contractor ? 'contractor_expense' : 'salaries_expense';
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
