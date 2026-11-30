<?php

namespace App\Enums;

enum EngagementStatus: string
{
    case Onboarding = 'onboarding';
    case Active = 'active';
    case Notice = 'notice';
    case Ended = 'ended';

    public function label(): string
    {
        return match ($this) {
            self::Onboarding => __('Onboarding'),
            self::Active => __('Active'),
            self::Notice => __('On notice'),
            self::Ended => __('Ended'),
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
