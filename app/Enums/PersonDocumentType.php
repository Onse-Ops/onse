<?php

namespace App\Enums;

enum PersonDocumentType: string
{
    case Passport = 'passport';
    case NationalId = 'national_id';
    case ResidencePermit = 'residence_permit';
    case TaxCertificate = 'tax_certificate';
    case ProofOfAddress = 'proof_of_address';
    case SourceOfFunds = 'source_of_funds';
    case SourceOfWealth = 'source_of_wealth';
    case BankReference = 'bank_reference';
    case Cv = 'cv';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Passport => __('Passport'),
            self::NationalId => __('National ID card'),
            self::ResidencePermit => __('Residence permit'),
            self::TaxCertificate => __('Tax number certificate'),
            self::ProofOfAddress => __('Proof of address'),
            self::SourceOfFunds => __('Source of funds'),
            self::SourceOfWealth => __('Source of wealth'),
            self::BankReference => __('Bank reference letter'),
            self::Cv => __('CV'),
            self::Other => __('Other document'),
        };
    }

    /** A passport or ID card proves identity (one is enough). */
    public function provesIdentity(): bool
    {
        return $this === self::Passport || $this === self::NationalId;
    }

    /**
     * Money matters (where funds and wealth come from, bank letters): shown
     * only to the person and to compliance, never to HR through people.manage.
     */
    public function isFinancial(): bool
    {
        return in_array($this, [self::SourceOfFunds, self::SourceOfWealth, self::BankReference], true);
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
