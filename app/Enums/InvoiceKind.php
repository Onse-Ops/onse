<?php

namespace App\Enums;

enum InvoiceKind: string
{
    case Sales = 'sales';
    case Purchase = 'purchase';

    public function label(): string
    {
        return match ($this) {
            self::Sales => __('Sales invoice'),
            self::Purchase => __('Purchase bill'),
        };
    }
}
