<?php

namespace App\Enums;

enum PayrollStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Approved = 'approved';
    case Paid = 'paid';

    public function label(): string
    {
        return match ($this) {
            self::Draft => __('Draft'),
            self::Submitted => __('Submitted'),
            self::Approved => __('Approved'),
            self::Paid => __('Paid'),
        };
    }

    /** Lines can be changed only while the run is a draft. */
    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    /** The accrual is posted from approval on. */
    public function isPosted(): bool
    {
        return $this === self::Approved || $this === self::Paid;
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $s) => ['value' => $s->value, 'label' => $s->label()], self::cases());
    }
}
