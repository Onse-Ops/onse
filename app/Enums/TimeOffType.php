<?php

namespace App\Enums;

enum TimeOffType: string
{
    case Vacation = 'vacation';
    case Sick = 'sick';
    case Unpaid = 'unpaid';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Vacation => __('Vacation'),
            self::Sick => __('Sick leave'),
            self::Unpaid => __('Unpaid leave'),
            self::Other => __('Other leave'),
        };
    }

    /** Only vacation is taken from the yearly allowance. */
    public function usesAllowance(): bool
    {
        return $this === self::Vacation;
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
