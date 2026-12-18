<?php

namespace App\Enums;

enum CounterpartyDocumentType: string
{
    case Contract = 'contract';
    case Amendment = 'amendment';
    case Order = 'order';
    case Nda = 'nda';
    case Certificate = 'certificate';
    case Kyc = 'kyc';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Contract => __('Contract'),
            self::Amendment => __('Amendment or addendum'),
            self::Order => __('Order or statement of work'),
            self::Nda => __('NDA'),
            self::Certificate => __('Certificate or licence'),
            self::Kyc => __('Company papers (KYC)'),
            self::Other => __('Other document'),
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
