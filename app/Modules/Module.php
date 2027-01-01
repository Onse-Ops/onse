<?php

namespace App\Modules;

use App\Enums\Permission;

/**
 * The parts of the app an owner can turn off for the whole instance
 * (product/modules.md). Everything else is core and always on. Code-defined
 * like Permission; whether one is on is answered by Modules only.
 */
enum Module: string
{
    case Structure = 'structure';
    case Employment = 'employment';
    case Payroll = 'payroll';
    case Agreements = 'agreements';
    case Compliance = 'compliance';
    case Equity = 'equity';
    case Budgets = 'budgets';
    case Commitments = 'commitments';
    case Invoicing = 'invoicing';
    case Crypto = 'crypto';

    public function label(): string
    {
        return match ($this) {
            self::Structure => __('Ownership and officers'),
            self::Employment => __('Employment, pay and time off'),
            self::Payroll => __('Payroll'),
            self::Agreements => __('Agreements and e-signature'),
            self::Compliance => __('Compliance'),
            self::Equity => __('Equity'),
            self::Budgets => __('Budgets'),
            self::Commitments => __('Commitments and payments calendar'),
            self::Invoicing => __('Invoices and bills'),
            self::Crypto => __('Crypto wallets'),
        };
    }

    /**
     * Modules this one can't work without.
     *
     * @return list<self>
     */
    public function requires(): array
    {
        return match ($this) {
            self::Payroll => [self::Employment],
            self::Compliance => [self::Structure],
            default => [],
        };
    }

    /**
     * Modules that can't work without this one.
     *
     * @return list<self>
     */
    public function requiredBy(): array
    {
        return array_values(array_filter(self::cases(), fn (self $m) => in_array($this, $m->requires(), true)));
    }

    /**
     * Permissions that mean nothing while this module is off. Structure,
     * commitments and invoicing have none: they use entities.* and finance.*.
     *
     * @return list<Permission>
     */
    public function permissions(): array
    {
        return array_values(array_filter(Permission::cases(), fn (Permission $p) => $p->module() === $this));
    }

    /** What an instance gets until its owner chooses. */
    public function onByDefault(): bool
    {
        return in_array($this, Edition::current()->defaultModules(), true);
    }
}
