<?php

namespace App\Enums;

enum CompensationPeriod: string
{
    case Monthly = 'monthly';
    case Annual = 'annual';
    case Hourly = 'hourly';
    case Daily = 'daily';
    case PerDeliverable = 'per_deliverable';

    public function label(): string
    {
        return match ($this) {
            self::Monthly => __('per month'),
            self::Annual => __('per year'),
            self::Hourly => __('per hour'),
            self::Daily => __('per day'),
            self::PerDeliverable => __('per deliverable'),
        };
    }

    /** Fixed monthly pay can be drafted into payroll automatically. */
    public function isFixedMonthly(): bool
    {
        return $this === self::Monthly || $this === self::Annual;
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
