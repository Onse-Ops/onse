<?php

namespace App\Enums;

enum OfficerRole: string
{
    case Director = 'director';
    case Ceo = 'ceo';
    case Cfo = 'cfo';
    case Secretary = 'secretary';
    case Signatory = 'signatory';
    case LegalRepresentative = 'legal_representative';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Director => __('Director'),
            self::Ceo => __('Chief executive'),
            self::Cfo => __('Chief financial officer'),
            self::Secretary => __('Company secretary'),
            self::Signatory => __('Authorised signatory'),
            self::LegalRepresentative => __('Legal representative'),
            self::Other => __('Other officer'),
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $r) => ['value' => $r->value, 'label' => $r->label()], self::cases());
    }
}
