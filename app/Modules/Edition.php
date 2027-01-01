<?php

namespace App\Modules;

use App\Enums\SystemRole;
use App\Support\Settings;
use RuntimeException;

/**
 * What an instance is installed as (product/modules.md §3.6): its defaults for
 * modules, accounts, P&L lines and roles. Chosen once, with ONSE_EDITION.
 * Only these methods may depend on it: a page or controller never asks for
 * the edition, a different behaviour is a module or a template.
 */
enum Edition: string
{
    case Business = 'business';

    /** Setting that remembers what the instance was installed as. */
    public const KEY = 'edition';

    public static function current(): self
    {
        // Missing while a config cached before editions existed is still in use.
        $value = (string) (config('onse.edition') ?: self::Business->value);

        return self::tryFrom($value) ?? throw new RuntimeException(
            "ONSE_EDITION is \"{$value}\", which is not an edition. Use one of: ".implode(', ', array_column(self::cases(), 'value')).'.',
        );
    }

    /**
     * Stops a start with another edition than the instance was installed as:
     * that would mix two charts of accounts. Called by the seeder, which runs
     * on every deploy.
     */
    public static function assertUnchanged(): void
    {
        $current = self::current()->value;
        $installed = Settings::get(self::KEY);
        if ($installed === null) {
            Settings::set(self::KEY, $current);

            return;
        }
        if ($installed !== $current) {
            throw new RuntimeException(
                "This instance was installed as \"{$installed}\", but ONSE_EDITION is \"{$current}\". An edition can't be changed on an existing database: set ONSE_EDITION={$installed}, or install a new instance.",
            );
        }
    }

    /**
     * Modules that are on until the owner chooses. One left out here ships
     * turned off.
     *
     * @return list<Module>
     */
    public function defaultModules(): array
    {
        return match ($this) {
            self::Business => Module::cases(),
        };
    }

    /**
     * Accounts every new company starts with. Each edition's chart must have
     * all the system accounts the engine looks up (EditionTest).
     *
     * @return list<array{code: string, name: string, type: string, parent?: string, postable?: bool, key?: string, ic?: bool}>
     */
    public function chartTemplate(): array
    {
        return match ($this) {
            self::Business => config('chart_of_accounts'),
        };
    }

    /**
     * P&L lines, and which accounts of the chart belong to which line.
     *
     * @return array{lines: list<array{code: string, name: string, kind: string, type: string}>, accounts: array<int|string, string>}
     */
    public function pnlTemplate(): array
    {
        return match ($this) {
            self::Business => ['lines' => config('pnl.lines'), 'accounts' => config('pnl.accounts')],
        };
    }

    /** @return list<SystemRole> */
    public function systemRoles(): array
    {
        return match ($this) {
            self::Business => SystemRole::cases(),
        };
    }
}
