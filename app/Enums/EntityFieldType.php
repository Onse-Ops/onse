<?php

namespace App\Enums;

enum EntityFieldType: string
{
    case Text = 'text';
    case LongText = 'long_text';
    case Number = 'number';
    case Date = 'date';
    case Url = 'url';
    case Select = 'select';
    case YesNo = 'yes_no';

    public function label(): string
    {
        return match ($this) {
            self::Text => __('Text'),
            self::LongText => __('Long text'),
            self::Number => __('Number or amount'),
            self::Date => __('Date'),
            self::Url => __('Link'),
            self::Select => __('Choice from a list'),
            self::YesNo => __('Yes / no'),
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
