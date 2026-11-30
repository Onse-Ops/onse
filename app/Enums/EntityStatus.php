<?php

namespace App\Enums;

enum EntityStatus: string
{
    case Active = 'active';
    case Dormant = 'dormant';
    case Liquidated = 'liquidated';

    public function label(): string
    {
        return match ($this) {
            self::Active => __('Active'),
            self::Dormant => __('Dormant'),
            self::Liquidated => __('Liquidated'),
        };
    }
}
