<?php

namespace Tests\Feature\Household;

use App\Enums\SystemRole;
use App\Ledger\Reports\Balances;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\Role;
use App\Models\User;
use App\Modules\Edition;
use App\Modules\Module;
use App\Modules\Modules;
use App\Setup\Setup;
use App\Support\Settings;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

/** The owner's first screens: from an empty instance to a usable one. */
class SetupTest extends HouseholdTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response('', 500)]); // no feed answers
        $this->actingAs($this->theOwner());
    }

    private function start(string $currency = 'EUR', string $locale = 'en'): Entity
    {
        $this->post(route('setup.books'), ['name' => 'Our home', 'currency' => $currency, 'locale' => $locale])->assertSessionHasNoErrors()->assertRedirect(route('setup.show', 'accounts'));

        return Entity::query()->sole();
    }

    /** @return array<string, string> */
    private function row(array $over = []): array
    {
        return ['name' => 'Bank', 'type' => 'bank', 'currency_code' => 'EUR', 'balance' => '1500.50', 'rate' => '', ...$over];
    }

    public function test_an_owner_without_books_is_taken_through_every_step(): void
    {
        $this->get(route('dashboard'))->assertRedirect(route('setup.show'));
        $this->get(route('setup.show'))->assertOk()->assertInertia(fn ($p) => $p->component('setup')->where('step', 'books')->where('books', null)->where('steps', ['books', 'accounts', 'crypto', 'people']));
        // Nothing else before there are books.
        $this->get(route('setup.show', 'people'))->assertInertia(fn ($p) => $p->where('step', 'books'));

        $books = $this->start('UAH', 'uk');
        $this->assertSame(['Our home', 'OUR-HOME', 'UAH'], [$books->name, $books->code, $books->functional_currency]);
        $this->assertSame('UAH', Settings::reportingCurrency());
        $this->assertSame('Продукти', $books->glAccounts()->where('code', '5110')->value('name'));

        $this->post(route('setup.accounts'), ['accounts' => [$this->row(['currency_code' => 'UAH'])]])->assertSessionHasNoErrors()->assertRedirect(route('setup.show', 'crypto'));
        $this->post(route('setup.crypto'), ['crypto' => true])->assertSessionHasNoErrors()->assertRedirect(route('setup.show', 'people'));
        $this->app->forgetScopedInstances();
        $this->assertTrue(Modules::on(Module::Crypto));

        // Not finished: home opens, with a way back.
        $this->get(route('dashboard'))->assertOk()->assertInertia(fn ($p) => $p->component('home')->where('setup', true));
        $this->post(route('setup.finish'))->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk()->assertInertia(fn ($p) => $p->where('setup', false));
        $this->get(route('setup.show'))->assertRedirect(route('dashboard'));
        $this->post(route('setup.crypto'), ['crypto' => false])->assertNotFound();
    }

    public function test_every_step_but_the_first_can_be_skipped(): void
    {
        $this->post(route('setup.finish'))->assertNotFound();
        $this->post(route('setup.accounts'), ['accounts' => [$this->row()]])->assertNotFound();
        $this->assertNotTrue(Settings::get(Setup::DONE));

        $this->start();
        foreach (['accounts' => 'crypto', 'crypto' => 'people', 'people' => null] as $step => $next) {
            $this->get(route('setup.show', $step))->assertOk()->assertInertia(fn ($p) => $p->where('step', $step)->where('next', $next));
        }
        $this->get(route('setup.show', 'nonsense'))->assertNotFound();
        $this->post(route('setup.finish'))->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_sending_the_first_step_twice_makes_one_set_of_books(): void
    {
        $this->start();
        $this->post(route('setup.books'), ['name' => 'Again', 'currency' => 'USD', 'locale' => 'pt'])->assertRedirect(route('setup.show', 'accounts'));
        $this->assertSame('Our home', Entity::query()->sole()->name);
        $this->assertSame('EUR', Settings::reportingCurrency());
        $this->assertSame('en', Settings::get(Edition::BOOKS_LOCALE));
    }

    public function test_the_code_comes_from_a_name_in_any_alphabet(): void
    {
        foreach (['Наш дім' => '/^NAS-DIM$/', '🏠' => '/^HOME$/', 'A nossa casa em Lisboa, Portugal' => '/^[A-Z0-9][A-Z0-9_-]{0,15}$/'] as $name => $code) {
            $books = app(Setup::class)->createBooks($name, 'EUR', 'en');
            $this->assertMatchesRegularExpression($code, $books->code);
            $books->glAccounts()->update(['parent_id' => null]);
            $books->glAccounts()->delete();
            $books->delete();
        }
    }

    public function test_bad_answers_are_refused(): void
    {
        $this->post(route('setup.books'), ['name' => '', 'currency' => 'USDT', 'locale' => 'xx'])->assertSessionHasErrors(['name', 'currency', 'locale']);
        $this->start();
        $this->post(route('setup.accounts'), ['accounts' => []])->assertSessionHasErrors('accounts');
        $this->post(route('setup.accounts'), ['accounts' => [$this->row(['type' => 'crypto_wallet'])]])->assertSessionHasErrors('accounts.0.type');
        $this->post(route('setup.accounts'), ['accounts' => [$this->row(), $this->row(['name' => 'B', 'balance' => 'abc'])]])->assertSessionHasErrors('accounts.1.balance');
        $this->assertSame(0, MoneyAccount::query()->count(), 'all or none');
    }

    public function test_accounts_open_with_what_is_there_today(): void
    {
        $books = $this->start();
        $this->post(route('setup.accounts'), ['accounts' => [$this->row(), $this->row(['name' => 'Visa', 'type' => 'card', 'balance' => '-200']), $this->row(['name' => 'Wallet', 'type' => 'cash', 'balance' => ''])]])->assertSessionHasNoErrors();

        $accounts = MoneyAccount::query()->where('entity_id', $books->id)->orderBy('id')->get();
        $balances = app(Balances::class)->forAccounts($accounts, CarbonImmutable::today(), 'EUR');
        $this->assertSame(['1500.5', '-200', '0'], $accounts->map(fn (MoneyAccount $a) => $balances[$a->id]['native'])->all());
        $this->assertSame(2, JournalEntry::query()->where('type', 'opening_balance')->where('status', 'posted')->count());

        // Going back and sending them again adds nothing twice.
        $this->post(route('setup.accounts'), ['accounts' => [$this->row(['name' => 'bank'])]])->assertSessionHasErrors('accounts.0.name');
        $this->post(route('setup.accounts'), ['accounts' => [$this->row(['name' => 'New']), $this->row(['name' => 'New'])]])->assertSessionHasErrors('accounts.1.name');
        $this->assertSame(3, MoneyAccount::query()->count());
    }

    public function test_without_a_rate_for_another_currency_the_owner_is_asked_for_it(): void
    {
        $this->start();
        $usd = $this->row(['name' => 'Dollars', 'currency_code' => 'USD', 'balance' => '100']);
        $this->post(route('setup.accounts'), ['accounts' => [$this->row(), $usd]])->assertSessionHasErrors('accounts.1.rate');
        $this->assertSame(0, MoneyAccount::query()->count());

        $this->post(route('setup.accounts'), ['accounts' => [$this->row(), [...$usd, 'rate' => '0.9']]])->assertSessionHasNoErrors();
        $entry = JournalEntry::query()->with('lines')->latest('id')->firstOrFail();
        $this->assertEquals(90, (float) $entry->lines->sum(fn ($l) => (float) $l->debit));

        // Kept, so the home screen counts the dollars too.
        $have = $this->get(route('dashboard'))->inertiaProps('widgets')['have'];
        $this->assertSame([false, '1590.5'], [$have['incomplete'], (string) BigDecimal::of($have['total'])->toScale(2, RoundingMode::HalfUp)->strippedOfTrailingZeros()]);
    }

    public function test_a_person_invited_by_email_gets_their_role_in_these_books_only(): void
    {
        Notification::fake();
        $books = $this->start();
        $adult = Role::findByName(SystemRole::Adult)->id;
        $this->post(route('setup.people'), ['name' => 'Ana', 'email' => 'Ana@Example.com', 'role_id' => $adult])->assertSessionHasNoErrors()->assertRedirect(route('setup.show', 'people'));

        $ana = User::query()->where('email', 'ana@example.com')->sole();
        Notification::assertSentTo($ana, ResetPassword::class);
        $this->assertTrue($ana->can('finance.post', $books));
        $this->assertFalse($ana->can('finance.post', $this->books('MINE')));
        $this->get(route('setup.show', 'people'))->assertInertia(fn ($p) => $p->where('people.0.email', 'ana@example.com')->where('people.0.roles', ['Adult']));

        // The same person twice, or as an owner.
        $this->post(route('setup.people'), ['name' => 'Ana', 'email' => 'ana@example.com', 'role_id' => $adult])->assertSessionHasErrors('email');
        $this->post(route('setup.people'), ['name' => 'Bo', 'email' => 'bo@example.com', 'role_id' => Role::findByName(SystemRole::Owner)->id])->assertSessionHasErrors('role_id');
        $this->assertDatabaseMissing('users', ['email' => 'bo@example.com']);
    }

    public function test_without_email_the_owner_gets_a_link_that_works(): void
    {
        config(['mail.default' => 'log']);
        $this->start();
        $this->get(route('setup.show', 'people'))->assertInertia(fn ($p) => $p->where('mailWorks', false));
        $response = $this->followingRedirects()->post(route('setup.people'), ['name' => 'Ana', 'email' => 'ana@example.com', 'role_id' => Role::findByName(SystemRole::Viewer)->id]);
        $link = $response->inertiaPage()['flash']['passwordLink'];
        $this->assertSame('ana@example.com', $link['email']);

        $this->app['auth']->logout();
        parse_str((string) parse_url($link['url'], PHP_URL_QUERY), $query);
        $token = basename((string) parse_url($link['url'], PHP_URL_PATH));
        $this->get($link['url'])->assertOk();
        $this->post(route('password.update'), ['token' => $token, 'email' => $query['email'], 'password' => 'Correct-Horse-42!', 'password_confirmation' => 'Correct-Horse-42!'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('Correct-Horse-42!', (string) User::query()->where('email', 'ana@example.com')->value('password')));
    }

    public function test_only_the_owner_sets_up(): void
    {
        $books = $this->start();
        foreach ([SystemRole::Adult, SystemRole::Viewer] as $role) {
            $this->actingAs($this->family($role, $books));
            $this->get(route('setup.show'))->assertForbidden();
            $this->post(route('setup.books'), ['name' => 'X', 'currency' => 'EUR', 'locale' => 'en'])->assertForbidden();
            $this->post(route('setup.accounts'), ['accounts' => [$this->row()]])->assertForbidden();
            $this->post(route('setup.crypto'), ['crypto' => true])->assertForbidden();
            $this->post(route('setup.people'), ['name' => 'B', 'email' => 'b@example.com', 'role_id' => Role::findByName($role)->id])->assertForbidden();
            $this->post(route('setup.finish'))->assertForbidden();
            $this->get(route('dashboard'))->assertOk()->assertInertia(fn ($p) => $p->where('setup', false));
        }
        $this->assertSame(0, MoneyAccount::query()->count());
    }

    public function test_the_feeds_are_asked_only_when_a_rate_is_needed_and_never_for_long(): void
    {
        $this->start();
        $usd = $this->row(['name' => 'Dollars', 'currency_code' => 'USD']);
        $this->post(route('setup.accounts'), ['accounts' => [[...$usd, 'balance' => '']]])->assertSessionHasNoErrors();
        $this->post(route('setup.accounts'), ['accounts' => [[...$usd, 'name' => 'More', 'rate' => '0.9']]])->assertSessionHasNoErrors();
        Http::assertNothingSent();

        $this->post(route('setup.accounts'), ['accounts' => [$this->row(['name' => 'Pounds', 'currency_code' => 'GBP'])]])->assertSessionHasErrors('accounts.0.rate');
        Http::assertSentCount(2); // the euro and the hryvnia feed, one try each
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'coingecko'));
    }

    public function test_a_rate_that_is_no_number_is_refused_even_without_a_balance(): void
    {
        $this->start();
        foreach (['abc', '0', '-2'] as $rate) {
            $this->post(route('setup.accounts'), ['accounts' => [$this->row(['currency_code' => 'USD', 'balance' => '', 'rate' => $rate])]])->assertSessionHasErrors('accounts.0.rate');
        }
        $this->assertSame(0, MoneyAccount::query()->count());
    }

    public function test_typed_rates_are_kept_whatever_the_order_of_the_accounts(): void
    {
        $this->start('UAH');
        $this->post(route('setup.accounts'), ['accounts' => [
            $this->row(['name' => 'Dollars', 'currency_code' => 'USD', 'balance' => '10', 'rate' => '41']),
            $this->row(['name' => 'Euros', 'currency_code' => 'EUR', 'balance' => '10', 'rate' => '45']),
        ]])->assertSessionHasNoErrors();
        $have = $this->get(route('dashboard'))->inertiaProps('widgets')['have'];
        $this->assertSame([false, '860'], [$have['incomplete'], (string) BigDecimal::of($have['total'])->toScale(2, RoundingMode::HalfUp)->strippedOfTrailingZeros()]);
    }
}
