<?php

namespace App\Setup;

use App\Enums\MoneyAccountType;
use App\Ledger\Fx\EcbRates;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\FetchExchangeRates;
use App\Ledger\Fx\ManualRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\Fx\NbuRates;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Ledger\MoneyAccounts;
use App\Models\Currency;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\Setting;
use App\Models\User;
use App\Modules\Edition;
use App\Support\Settings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The first minutes of a new instance: a few questions to the owner instead
 * of a tour through the settings. Which questions is up to the edition
 * (Edition::setupSteps(); none = no setup). Everything it does can also be
 * done, and changed later, on the ordinary screens.
 */
final class Setup
{
    /** Setting: true once the owner went through it. */
    public const DONE = 'setup_done';

    public const BOOKS = 'books';

    public const ACCOUNTS = 'accounts';

    public const CRYPTO = 'crypto';

    public const PEOPLE = 'people';

    public function __construct(private readonly MoneyAccounts $accounts, private readonly ExchangeRates $rates, private readonly ManualRates $manual) {}

    /** Whether there is a setup this user should finish. */
    public static function waitsFor(?User $user): bool
    {
        return Edition::current()->setupSteps() !== [] && $user !== null && $user->access()->isOwner && Settings::get(self::DONE) !== true;
    }

    /** The books it sets up: the first ones, whoever added them. */
    public static function books(): ?Entity
    {
        return Entity::query()->orderBy('id')->first();
    }

    public static function finish(): void
    {
        Settings::set(self::DONE, true);
    }

    /** Called twice (a double click, two tabs) it still makes one set of books. */
    public function createBooks(string $name, string $currency, string $locale): Entity
    {
        return DB::transaction(function () use ($name, $currency, $locale) {
            DB::table('settings')->insertOrIgnore(['key' => self::DONE, 'value' => 'false', 'created_at' => now(), 'updated_at' => now()]);
            Setting::query()->whereKey(self::DONE)->lockForUpdate()->firstOrFail();
            if (($books = self::books()) !== null) {
                return $books;
            }

            // Before the books: their categories are written in this language.
            Settings::set(Edition::BOOKS_LOCALE, $locale);
            Settings::set(Settings::REPORTING_CURRENCY, $currency);
            Currency::query()->where('code', $currency)->update(['is_active' => true]);

            return Entity::query()->create(['code' => self::code($name), 'name' => $name, 'functional_currency' => $currency]);
        });
    }

    /** Short code of the books, from their name in any alphabet. */
    private static function code(string $name): string
    {
        $code = trim(mb_strtoupper(Str::limit(Str::slug(Str::ascii($name)), 16, '')), '-_');

        return preg_match('/^[A-Z0-9][A-Z0-9_-]*$/', $code) === 1 ? $code : 'HOME';
    }

    /**
     * All of them or none. Errors name the row: accounts.N.field.
     *
     * @param  list<array{name: string, type: string, currency_code: string, balance?: string|null, rate?: string|null}>  $rows
     */
    public function openAccounts(Entity $books, array $rows, User $user): void
    {
        // Only for amounts that need one: an empty balance or a typed rate doesn't.
        $this->fetchMissingRates($books, array_column(array_filter($rows, fn (array $r) => filled($r['balance'] ?? null) && blank($r['rate'] ?? null)), 'currency_code'));

        DB::transaction(function () use ($books, $rows, $user) {
            Entity::query()->whereKey($books->id)->lockForUpdate()->firstOrFail();
            $taken = MoneyAccount::query()->where('entity_id', $books->id)->get(['name', 'currency_code'])
                ->map(fn (MoneyAccount $a) => mb_strtolower($a->name).'|'.$a->currency_code)->all();

            foreach ($rows as $i => $row) {
                $key = mb_strtolower($row['name']).'|'.$row['currency_code'];
                if (in_array($key, $taken, true)) {
                    throw ValidationException::withMessages(["accounts.{$i}.name" => __('There is already an account with this name and currency.')]);
                }
                $taken[] = $key;
                Currency::query()->where('code', $row['currency_code'])->update(['is_active' => true]);

                try {
                    $this->accounts->open($books, MoneyAccountType::from($row['type']), [
                        'name' => $row['name'], 'currency_code' => $row['currency_code'],
                        'opening_balance' => $row['balance'] ?? null, 'opening_date' => CarbonImmutable::today()->toDateString(), 'opening_rate' => $row['rate'] ?? null,
                    ], $user);
                } catch (LedgerException $e) {
                    $field = $e->field === 'opening_rate' ? 'rate' : 'balance';
                    throw ValidationException::withMessages(["accounts.{$i}.{$field}" => $e->getMessage()]);
                }
                if (filled($row['rate'] ?? null)) {
                    $this->rememberRate($row['currency_code'], $books->functional_currency, (string) $row['rate'], $user);
                }
            }
        });
    }

    /**
     * Rates come once a day, so a new instance has none yet: ask the feeds
     * now. Without them (no internet) the owner is asked for the rate.
     *
     * @param  list<string>  $currencies
     */
    private function fetchMissingRates(Entity $books, array $currencies): void
    {
        $today = CarbonImmutable::today();
        $missing = array_filter(array_unique($currencies), function (string $c) use ($books, $today) {
            try {
                $this->rates->rate($c, $books->functional_currency, $today);

                return false;
            } catch (MissingRateException) {
                return true;
            }
        });
        if ($missing === []) {
            return;
        }
        Currency::query()->whereIn('code', $missing)->update(['is_active' => true]);
        // Someone is waiting: the two feeds of ordinary currencies, one short try.
        (new FetchExchangeRates([new EcbRates(5, 1), new NbuRates(5, 1)]))->handle($today);
    }

    /** What the owner said one unit is worth, kept for today so that totals can use it too. */
    private function rememberRate(string $currency, string $main, string $rate, User $user): void
    {
        $value = Money::of(str_replace([',', ' ', "\u{00A0}"], ['.', '', ''], $rate));
        if ($currency === $main || ! $value->isPositive()) {
            return;
        }
        // ManualRates takes how many units one `base` buys.
        $item = $currency === 'EUR'
            ? ['currency' => $main, 'base' => 'EUR', 'per_eur' => Money::str($value)]
            : ['currency' => $currency, 'base' => $main, 'per_eur' => Money::str(BigDecimal::one()->dividedBy($value, Money::SCALE, RoundingMode::HalfUp))];
        try {
            $this->manual->save([...$item, 'date' => CarbonImmutable::today()->toDateString()], $user);
        } catch (ValidationException) {
            // The main currency has no rate to the euro either: the books are
            // right, and totals say that a rate is missing.
        }
    }
}
