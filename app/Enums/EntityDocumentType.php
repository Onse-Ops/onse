<?php

namespace App\Enums;

enum EntityDocumentType: string
{
    case Incorporation = 'incorporation';
    case Articles = 'articles';
    case RegisterExtract = 'register_extract';
    case Shareholders = 'shareholders';
    case Resolution = 'resolution';
    case Licence = 'licence';
    case Tax = 'tax';
    case Bank = 'bank';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Incorporation => __('Certificate of incorporation'),
            self::Articles => __('Memorandum and articles'),
            self::RegisterExtract => __('Register extract'),
            self::Shareholders => __('Register of shareholders'),
            self::Resolution => __('Resolution or minutes'),
            self::Licence => __('Licence or permit'),
            self::Tax => __('Tax registration'),
            self::Bank => __('Bank document'),
            self::Other => __('Other document'),
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
