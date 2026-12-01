<?php

namespace App\Enums;

enum PersonDocumentType: string
{
    case Passport = 'passport';
    case NationalId = 'national_id';
    case ResidencePermit = 'residence_permit';
    case TaxCertificate = 'tax_certificate';
    case ProofOfAddress = 'proof_of_address';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Passport => __('Passport'),
            self::NationalId => __('National ID card'),
            self::ResidencePermit => __('Residence permit'),
            self::TaxCertificate => __('Tax number certificate'),
            self::ProofOfAddress => __('Proof of address'),
            self::Other => __('Other document'),
        };
    }

    /** A passport or ID card proves identity (one is enough). */
    public function provesIdentity(): bool
    {
        return $this === self::Passport || $this === self::NationalId;
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
