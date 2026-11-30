<?php

namespace App\Enums;

enum MoneyAccountType: string
{
    case Bank = 'bank';
    case Cash = 'cash';
    case Card = 'card';
    case CryptoWallet = 'crypto_wallet';
    case PaymentProvider = 'payment_provider';
    /** Money a person paid for the company: a liability "owed to X". */
    case Personal = 'personal';

    public function isLiability(): bool
    {
        return $this === self::Personal;
    }

    /** Chart-of-accounts parent the backing GL account is created under. */
    public function parentSystemKey(): string
    {
        return match ($this) {
            self::CryptoWallet => 'crypto_assets',
            self::Personal => 'owed_to_individuals',
            default => 'cash_and_equivalents',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Bank => __('Bank account'),
            self::Cash => __('Cash'),
            self::Card => __('Card'),
            self::CryptoWallet => __('Crypto wallet'),
            self::PaymentProvider => __('Payment provider'),
            self::Personal => __('Personal (paid by a person)'),
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
