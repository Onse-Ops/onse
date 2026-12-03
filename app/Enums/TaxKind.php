<?php

namespace App\Enums;

/**
 * How a tax rate behaves on a line. Only standard and reduced rates add tax;
 * a reverse charge adds none on our sales, and on a purchase the buyer
 * self-assesses it (Dr VAT recoverable / Cr VAT payable).
 */
enum TaxKind: string
{
    case Standard = 'standard';
    case Reduced = 'reduced';
    case Zero = 'zero';
    case Exempt = 'exempt';
    case OutOfScope = 'out_of_scope';
    case ReverseCharge = 'reverse_charge';

    public function label(): string
    {
        return match ($this) {
            self::Standard => __('Standard rate'),
            self::Reduced => __('Reduced rate'),
            self::Zero => __('Zero rate'),
            self::Exempt => __('Exempt'),
            self::OutOfScope => __('Outside the scope of tax'),
            self::ReverseCharge => __('Reverse charge'),
        };
    }

    /** Whether tax is added to the invoice. */
    public function charges(): bool
    {
        return $this === self::Standard || $this === self::Reduced;
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
