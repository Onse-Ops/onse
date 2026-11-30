<?php

namespace App\Enums;

enum CounterpartyKind: string
{
    case Vendor = 'vendor';
    case Customer = 'customer';
    case Both = 'both';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Vendor => __('Vendor'),
            self::Customer => __('Customer'),
            self::Both => __('Vendor and customer'),
            self::Other => __('Other'),
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
