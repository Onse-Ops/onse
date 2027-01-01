<?php

namespace Tests\Feature\Household;

use App\Banking\BankInbox;
use App\Enums\MoneyAccountType;
use App\Enums\SystemRole;
use App\Ledger\ChartOfAccounts;
use App\Models\BudgetVersion;
use App\Models\Commitment;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\Settings;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\Support\Str;

/** Every page opens for each family role, with a little of everything in the books. */
class HouseholdPagesTest extends HouseholdTestCase
{
    private const SKIP = ['sign.', 'logout', 'password.', 'two-factor', 'passkey', 'auth.authentik', 'well-known', 'login', 'storage.', 'sanctum.', 'verification.', 'home', 'mcp', 'confirm',
        'finance.rules.entries.edit']; // opens only entries made by a posting rule

    /** Downloads and JSON endpoints. */
    private const FILES = ['export', 'download', 'payslip', 'invoice', 'logo', 'candidates', 'lookup', 'preview'];

    private Entity $ours;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ours = $this->books();
        $owner = $this->theOwner();
        $gl = ChartOfAccounts::createChild(ChartOfAccounts::system($this->ours, MoneyAccountType::Bank->parentSystemKey()), 'Bank', ['currency_code' => 'EUR']);
        $bank = MoneyAccount::query()->create(['entity_id' => $this->ours->id, 'gl_account_id' => $gl->id, 'name' => 'Bank', 'type' => MoneyAccountType::Bank, 'currency_code' => 'EUR']);
        $shop = Counterparty::query()->create(['name' => 'Landlord', 'kind' => 'vendor']);
        $category = fn (string $code) => GlAccount::query()->where('entity_id', $this->ours->id)->where('code', $code)->value('id');

        $this->actingAs($owner);
        foreach ([true, false] as $post) {
            $this->post(route('finance.transactions.store', 'expense'), ['entity_id' => $this->ours->id, 'date' => now()->toDateString(), 'money_account_id' => $bank->id,
                'category_id' => $category('5010'), 'counterparty_id' => $shop->id, 'amount' => '900', 'description' => 'Rent', 'post' => $post])->assertSessionHasNoErrors();
        }
        app(BankInbox::class)->importLines($bank, [['date' => now()->toDateString(), 'amount' => '-12', 'description' => 'BAKERY', 'reference' => 'R1', 'counterparty' => null]], 's', [], $owner);
        $this->post(route('finance.commitments.store'), ['entity_id' => $this->ours->id, 'type' => 'expense', 'description' => 'Rent', 'counterparty_id' => $shop->id, 'money_account_id' => $bank->id,
            'category_id' => $category('5010'), 'amount' => '900', 'every_months' => 1, 'next_date' => now()->addDays(3)->toDateString(), 'payment_method' => 'direct_debit', 'responsible_ids' => [$owner->id]])->assertSessionHasNoErrors();
        $this->post(route('budgets.store'), ['year' => (int) now()->format('Y'), 'name' => 'Plan'])->assertSessionHasNoErrors();
        $this->post(route('finance.reports.net-worth.store'), ['entity_id' => $this->ours->id, 'kind_id' => $category('1700'), 'name' => 'Flat', 'date' => now()->toDateString(), 'amount' => '300000'])->assertSessionHasNoErrors();
    }

    /** @return list<array{string, string}> name, url */
    private function pages(): array
    {
        $bindings = array_filter([
            'entity' => $this->ours->id,
            'version' => BudgetVersion::query()->value('id'),
            'entry' => JournalEntry::query()->where('status', 'draft')->where('type', 'expense')->value('id'),
            'moneyAccount' => MoneyAccount::query()->value('id'),
            'money_account' => MoneyAccount::query()->value('id'),
            'counterparty' => Counterparty::query()->value('id'),
            'commitment' => Commitment::query()->value('id'),
        ]);
        $this->assertCount(7, $bindings);
        $pages = [];
        foreach (Router::getRoutes() as $route) {
            /** @var Route $route */
            $name = (string) $route->getName();
            if (! in_array('GET', $route->methods(), true) || $name === '' || Str::startsWith($name, self::SKIP) || Str::contains($name, self::FILES)
                || Str::startsWith($route->uri(), ['mcp', 'api/', 'up', '_']) || array_diff($route->parameterNames(), array_keys($bindings)) !== []) {
                continue;
            }
            $pages[] = [$name, route($name, array_intersect_key($bindings, array_flip($route->parameterNames())))];
        }

        return $pages;
    }

    public function test_every_page_opens_or_refuses_for_every_role(): void
    {
        $pages = $this->pages();
        $this->assertGreaterThan(40, count($pages));
        $opened = [];
        foreach (['owner' => $this->theOwner(), 'adult' => $this->family(SystemRole::Adult, $this->ours), 'viewer' => $this->family(SystemRole::Viewer, $this->ours)] as $who => $user) {
            foreach ($pages as [$name, $url]) {
                $status = $this->actingAs($user)->get($url)->status();
                $this->assertLessThan(500, $status, "{$who}: {$name} ({$url}) returned {$status}");
                if ($status < 400) {
                    $opened[$who][] = $name;
                } elseif ($who === 'owner') {
                    // Only what belongs to a module that is off.
                    $this->assertSame(404, $status, "{$name} ({$url}) returned {$status}");
                }
            }
        }
        // Everyone in the family gets to the everyday pages.
        foreach ($opened as $who => $names) {
            foreach (['dashboard', 'finance.transactions.index', 'finance.money-accounts.index', 'finance.reports.net-worth', 'finance.reports.categories', 'pnl.index', 'budgets.index', 'finance.payments.index', 'finance.commitments.index', 'finance.counterparties.show', 'holding.entities.show'] as $name) {
                $this->assertContains($name, $names, $who);
            }
        }
        $this->assertSame([], array_diff($opened['viewer'], $opened['adult']));
        $this->assertSame([], array_diff($opened['adult'], $opened['owner']));
    }

    public function test_every_page_opens_for_the_owner_with_every_module_on(): void
    {
        Settings::set(Modules::KEY, array_fill_keys(array_column(Module::cases(), 'value'), true));
        $this->app->forgetScopedInstances();
        foreach ($this->pages() as [$name, $url]) {
            $status = $this->actingAs($this->theOwner())->get($url)->status();
            $this->assertLessThan(400, $status, "{$name} ({$url}) returned {$status}");
        }
    }

    public function test_the_report_ends_with_what_is_left_over(): void
    {
        $rows = collect($this->actingAs($this->theOwner())->get(route('pnl.index', ['entity' => $this->ours->id]))->assertOk()->inertiaProps('statement')['rows'])->keyBy('code');
        $this->assertSame('900', $rows['housing']['actual']);
        $this->assertSame('-900', $rows['left_over']['actual']);
        // The flat was there before the books: no gain.
        $this->assertSame('0', $rows['value_change']['actual']);
    }
}
