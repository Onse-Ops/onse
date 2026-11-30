<?php

namespace App\Enums;

enum AgreementStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case PartiallySigned = 'partially_signed';
    case Signed = 'signed';
    case Declined = 'declined';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Sent => __('Sent'),
            self::PartiallySigned => __('Partially signed'),
            self::Signed => __('Signed'),
            self::Declined => __('Declined'),
            self::Void => __('Void'),
        };
    }

    public function isOpen(): bool
    {
        return $this === self::Sent || $this === self::PartiallySigned;
    }
}
