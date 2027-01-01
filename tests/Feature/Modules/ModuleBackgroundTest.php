<?php

namespace Tests\Feature\Modules;

use App\Commitments\PaymentMatcher;
use App\Console\Commands\ModuleCommand;
use App\Crypto\SyncWallet;
use App\Enums\JournalType;
use App\Jobs\SyncWalletJob;
use App\Ledger\Operations\RecordCashflow;
use App\Models\Commitment;
use App\Models\Engagement;
use App\Models\ExpectedPayment;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\WalletTransaction;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\Settings;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Crypto\CryptoTestCase;

/** What runs by itself stops with its module. */
class ModuleBackgroundTest extends CryptoTestCase
{
    /** Scheduled work that belongs to no module. */
    private const CORE = [
        'health:heartbeat', 'fx:fetch', 'ledger:verify', 'entities:document-reminders', 'counterparties:document-reminders',
        'compliance:sweep-exports', // deletes leftover files: must not stop with compliance
        'demo:reset',
    ];

    private const COMMANDS = [
        'payroll:draft' => Module::Payroll,
        'pnl:alerts' => Module::Budgets,
        'commitments:run' => Module::Commitments,
        'payments:alerts' => Module::Commitments,
        'compliance:reminders' => Module::Compliance,
        'agreements:reminders' => Module::Agreements,
        'counterparties:file-agreements' => Module::Agreements,
        'wallets:sync' => Module::Crypto,
    ];

    private function off(Module ...$modules): void
    {
        Settings::set(Modules::KEY, array_fill_keys(array_map(fn (Module $m) => $m->value, $modules), false));
        $this->app->forgetScopedInstances();
    }

    public function test_every_scheduled_command_belongs_to_a_module_or_is_core(): void
    {
        $commands = Artisan::all();
        $events = app(Schedule::class)->events();
        $this->assertNotEmpty($events);

        foreach ($events as $event) {
            /** @var Event $event */
            $name = preg_match("/artisan'?\"?\s+([\w:-]+)/", (string) $event->command, $m) === 1 ? $m[1] : (string) $event->description;
            $module = ($commands[$name] ?? null) instanceof ModuleCommand;
            $this->assertNotSame(in_array($name, self::CORE, true), $module, "{$name}: extend ModuleCommand, or list it as core here (not both).");
        }
    }

    public function test_every_module_command_is_checked_here(): void
    {
        $found = array_map(fn (ModuleCommand $c) => $c->module(), array_filter(Artisan::all(), fn ($c, string $name) => $c instanceof ModuleCommand && $c->getName() === $name, ARRAY_FILTER_USE_BOTH));
        $expected = self::COMMANDS;
        ksort($found);
        ksort($expected);
        $this->assertSame($expected, $found);
    }

    /** @return array<string, array{string, Module}> */
    public static function commands(): array
    {
        $out = [];
        foreach (self::COMMANDS as $name => $module) {
            $out[$name] = [$name, $module];
        }

        return $out;
    }

    #[DataProvider('commands')]
    public function test_a_command_says_so_and_stops_while_its_module_is_off(string $name, Module $module): void
    {
        $this->artisan($name)->doesntExpectOutputToContain('turned off')->assertSuccessful();

        $this->off($module);
        $this->artisan($name)->expectsOutputToContain("\"{$module->value}\" is turned off")->assertSuccessful();
    }

    public function test_payroll_is_not_drafted_while_employment_is_off(): void
    {
        $entity = $this->entity();
        Engagement::query()->create(['person_id' => Person::factory()->create()->id, 'entity_id' => $entity->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01'])
            ->compensations()->create(['amount' => '1000', 'currency_code' => 'EUR', 'effective_from' => '2026-01-01']);

        // Payroll itself was left on, but it can't work without employment.
        $this->off(Module::Employment);
        $this->artisan('payroll:draft')->assertSuccessful();
        $this->assertSame(0, PayrollRun::query()->count());

        $this->off();
        $this->artisan('payroll:draft')->assertSuccessful();
        $this->assertSame(1, PayrollRun::query()->count());
    }

    public function test_a_sync_queued_before_wallets_were_turned_off_does_nothing(): void
    {
        Queue::fake();
        $wallet = $this->wallet($this->entity());
        $wallet->forceFill(['sync_requested_at' => now()])->save();
        $this->chain->add($wallet, 'USDT', $this->transfer('0xinc', self::VENDOR, self::WALLET, '100'));

        $this->off(Module::Crypto);
        (new SyncWalletJob($wallet->fresh()))->handle(app(SyncWallet::class));
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertNull($wallet->fresh()->sync_requested_at, 'it no longer shows as syncing');

        $this->off();
        (new SyncWalletJob($wallet->fresh()))->handle(app(SyncWallet::class));
        $this->assertSame(1, WalletTransaction::query()->count());
    }

    public function test_the_matcher_leaves_payments_alone_while_commitments_are_off(): void
    {
        $this->travelTo('2026-06-10 09:00');
        $wallet = $this->wallet($this->entity());
        $token = $this->token($wallet, 'USDT');
        $this->rate('USDT', '0.9', '2026-06-10');
        $this->actingAs($this->owner())->post(route('finance.commitments.store'), [
            'entity_id' => $wallet->entity_id, 'type' => 'expense', 'description' => 'Hosting', 'money_account_id' => $token->money_account_id,
            'category_id' => $this->account($wallet->entity, '6400')->id, 'amount' => '120', 'every_months' => 1, 'next_date' => '2026-06-12', 'payment_method' => 'crypto',
            'responsible_ids' => [auth()->id()],
        ])->assertSessionHasNoErrors();
        $payment = ExpectedPayment::query()->where('commitment_id', Commitment::query()->sole()->id)->orderBy('due_on')->firstOrFail();
        $payment->commitment->update(['counterparty_id' => null]);
        $entry = $this->postedEntryFor($payment);

        $this->off(Module::Commitments);
        PaymentMatcher::entryPostedAfterCommit($entry);
        $this->assertSame('open', $payment->fresh()->status);

        $this->off();
        PaymentMatcher::entryPostedAfterCommit($entry);
        $this->assertSame('paid', $payment->fresh()->status);
    }

    /** The payment recorded by hand and posted, without the matcher hearing of it. */
    private function postedEntryFor(ExpectedPayment $payment): JournalEntry
    {
        $c = $payment->commitment;
        $entry = app(RecordCashflow::class)->handle(JournalType::Expense, [
            'entity_id' => $c->entity_id, 'date' => '2026-06-10', 'money_account_id' => $c->money_account_id, 'category_id' => $c->category_id,
            'amount' => '120', 'counterparty_id' => null, 'description' => 'Hosting',
        ], auth()->user(), true);
        $payment->forceFill(['journal_entry_id' => $entry->id])->save();

        return $entry->fresh();
    }
}
