<?php

namespace App\Enums;

/** How a commitment is paid: it decides what can go wrong and when to warn. */
enum PaymentMethod: string
{
    case Card = 'card';
    case DirectDebit = 'direct_debit';
    case Transfer = 'transfer';
    case Crypto = 'crypto';

    public function label(): string
    {
        return match ($this) {
            self::Card => __('Charged to a card'),
            self::DirectDebit => __('Direct debit'),
            self::Transfer => __('Bank transfer'),
            self::Crypto => __('Crypto transfer'),
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $m) => ['value' => $m->value, 'label' => $m->label()], self::cases());
    }
}
