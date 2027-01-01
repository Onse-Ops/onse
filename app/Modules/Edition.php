<?php

namespace App\Modules;

use App\Enums\SystemRole;
use App\Home\HomeWidgets;
use App\Setup\Setup;
use App\Support\Locales;
use App\Support\Settings;
use Database\Seeders\DemoData;
use Database\Seeders\DemoSeeder;
use Database\Seeders\HouseholdDemoSeeder;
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
    /** A family (product/household.md), shown as "Onse Home". */
    case Household = 'household';

    /** Setting that remembers what the instance was installed as. */
    public const KEY = 'edition';

    /** Setting with the language category names are written in (Household). */
    public const BOOKS_LOCALE = 'books_locale';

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
            self::Household => [Module::Budgets, Module::Commitments],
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
            // Stored text: in the language of the books, whoever reads them.
            self::Household => array_map(fn (array $row) => [...$row, 'name' => __($row['name'], [], self::booksLocale())], config('household.chart')),
        };
    }

    private static function booksLocale(): string
    {
        $locale = Settings::get(self::BOOKS_LOCALE);

        return is_string($locale) && in_array($locale, Locales::supported(), true) ? $locale : 'en';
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
            self::Household => config('household.pnl'),
        };
    }

    /**
     * Questions to the owner of a new instance (App\Setup\Setup), in order;
     * empty = none.
     *
     * @return list<string>
     */
    public function setupSteps(): array
    {
        return match ($this) {
            self::Business => [],
            self::Household => [Setup::BOOKS, Setup::ACCOUNTS, Setup::CRYPTO, Setup::PEOPLE],
        };
    }

    /**
     * Role of someone whose first sign-in through SSO creates their account,
     * unless AUTHENTIK_DEFAULT_ROLE says otherwise. It holds for all books, so
     * a family gives none: the owner shares books with them.
     */
    public function ssoDefaultRole(): ?string
    {
        return match ($this) {
            self::Business => SystemRole::Employee->value,
            self::Household => null,
        };
    }

    /** @return class-string<DemoData> */
    public function demoData(): string
    {
        return match ($this) {
            self::Business => DemoSeeder::class,
            self::Household => HouseholdDemoSeeder::class,
        };
    }

    /**
     * What the home screen is made of (App\Home\HomeWidgets), in order;
     * empty = the dashboard.
     *
     * @return list<string>
     */
    public function homeWidgets(): array
    {
        return match ($this) {
            self::Business => [],
            self::Household => [HomeWidgets::HAVE, HomeWidgets::MONTH, HomeWidgets::TO_SORT, HomeWidgets::DUE, HomeWidgets::BUDGET],
        };
    }

    /**
     * Folder with texts this edition says differently, read over lang/*.json:
     * keyed by the same English text, one file per language, English included.
     * null = the app's own words.
     */
    public function wording(): ?string
    {
        return match ($this) {
            self::Business => null,
            self::Household => lang_path('household'),
        };
    }

    /**
     * Document types a new instance starts with, and where each is offered;
     * null = the ones the app came with (App\Documents\DocumentTypes).
     *
     * @return array<string, list<string>>|null
     */
    public function documentTypes(): ?array
    {
        return match ($this) {
            self::Business => null,
            self::Household => config('household.document_types'),
        };
    }

    /** @return list<SystemRole> */
    public function systemRoles(): array
    {
        return match ($this) {
            self::Business => [SystemRole::Owner, SystemRole::Finance, SystemRole::Hr, SystemRole::Manager, SystemRole::Auditor, SystemRole::Compliance, SystemRole::Employee],
            self::Household => [SystemRole::Owner, SystemRole::Adult, SystemRole::Viewer],
        };
    }
}
