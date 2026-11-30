<?php

namespace App\Enums;

enum AgreementType: string
{
    case Employment = 'employment_contract';
    case Service = 'service_agreement';
    case Amendment = 'amendment';
    case Nda = 'nda';
    case IpAssignment = 'ip_assignment';
    case Policy = 'policy';
    case EquityGrant = 'equity_grant';
    case Termination = 'termination';

    public function label(): string
    {
        return match ($this) {
            self::Employment => __('Employment contract'),
            self::Service => __('Service agreement'),
            self::Amendment => __('Amendment'),
            self::Nda => __('NDA'),
            self::IpAssignment => __('IP assignment'),
            self::Policy => __('Policy acknowledgement'),
            self::EquityGrant => __('Equity grant'),
            self::Termination => __('Termination agreement'),
        };
    }

    /** @return list<array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(fn (self $t) => ['value' => $t->value, 'label' => $t->label()], self::cases());
    }
}
