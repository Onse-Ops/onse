<?php

namespace App\Enums;

/**
 * What a company may require from its officers and beneficial owners. A
 * fixed catalogue: Settings → Compliance picks which apply to which role.
 */
enum ComplianceRequirement: string
{
    case Identity = 'identity';
    case ProofOfAddress = 'proof_of_address';
    case SourceOfFunds = 'source_of_funds';
    case SourceOfWealth = 'source_of_wealth';
    case BankReference = 'bank_reference';
    case TaxCertificate = 'tax_certificate';
    case Cv = 'cv';

    public function label(): string
    {
        return match ($this) {
            self::Identity => __('Passport or ID card'),
            self::ProofOfAddress => __('Proof of address'),
            self::SourceOfFunds => __('Source of funds'),
            self::SourceOfWealth => __('Source of wealth'),
            self::BankReference => __('Bank reference letter'),
            self::TaxCertificate => __('Tax number certificate'),
            self::Cv => __('CV'),
        };
    }

    /**
     * Documents that satisfy it (any one).
     *
     * @return list<PersonDocumentType>
     */
    public function documentTypes(): array
    {
        return match ($this) {
            self::Identity => [PersonDocumentType::Passport, PersonDocumentType::NationalId],
            self::ProofOfAddress => [PersonDocumentType::ProofOfAddress],
            self::SourceOfFunds => [PersonDocumentType::SourceOfFunds],
            self::SourceOfWealth => [PersonDocumentType::SourceOfWealth],
            self::BankReference => [PersonDocumentType::BankReference],
            self::TaxCertificate => [PersonDocumentType::TaxCertificate],
            self::Cv => [PersonDocumentType::Cv],
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $r) => ['value' => $r->value, 'label' => $r->label()], self::cases());
    }
}
