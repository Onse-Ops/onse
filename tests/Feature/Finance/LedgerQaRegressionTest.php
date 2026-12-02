<?php

namespace Tests\Feature\Finance;

use App\Enums\JournalType;
use App\Enums\SystemRole;
use App\Ledger\Approvals;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\LedgerException;
use App\Ledger\Operations\OperationSupport;
use App\Ledger\Operations\RecordIntercompanyTransfer;
use App\Ledger\Reports\Balances;
use App\Ledger\Reports\TrialBalance;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\SetExchangeRatesTool;
use App\Models\Entity;
use App\Models\ExchangeRate;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Regressions from the ledger QA pass: report date ranges, oversized numbers,
 * manual rates, intercompany approval and amounts, comma decimals and
 * zero balances without a rate.
 */
class LedgerQaRegressionTest extends LedgerTestCase
{
    private const D = '2026-03-10';

    private Entity $hold;

    private User $fin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hold = $this->entity('HOLD', 'EUR');
        $this->rate('USD', '0.921658986175115207', self::D);
        $this->fin = $this->userWithRole(SystemRole::Finance);
    }

    /** @param array<string, mixed> $extra */
    private function expense(MoneyAccount $acc, string $amount, array $extra = []): TestResponse
    {
        return $this->actingAs($this->fin)->post(route('finance.transactions.store', 'expense'), array_merge([
            'entity_id' => $this->hold->id, 'date' => self::D, 'money_account_id' => $acc->id,
            'category_id' => $this->account($this->hold, '6400')->id, 'amount' => $amount, 'description' => 'SaaS', 'post' => true,
        ], $extra));
    }

    /** @return array<string, mixed> */
    private function props(string $url): array
    {
        return $this->actingAs($this->fin)->get($url)->assertOk()->viewData('page')['props'];
    }

    public function test_trial_balance_ignores_entries_after_as_of_even_when_from_is_later(): void
    {
        $eur = $this->moneyAccount($this->hold);
        $this->expense($eur, '100', ['date' => '2026-01-10'])->assertSessionHasNoErrors();
        $this->expense($eur, '40', ['date' => '2026-03-10'])->assertSessionHasNoErrors();

        // The report itself: the prior result never reaches past as_of.
        $tb = app(TrialBalance::class)->build($this->hold, CarbonImmutable::parse('2026-01-31'), CarbonImmutable::parse('2026-04-01'));
        $this->assertTrue($tb['balanced'], (string) json_encode($tb['totals']));
        $this->assertSame(['100', '100'], [$tb['totals']['debit'], $tb['totals']['credit']]);

        // The page drops a start after the as-of date: cumulative to Jan 31.
        $props = $this->props(route('finance.reports.trial-balance', ['entity' => $this->hold->id, 'as_of' => '2026-01-31', 'from' => '2026-04-01']));
        $this->assertNull($props['filters']['from']);
        $this->assertTrue($props['report']['balanced']);
        $this->assertSame('100', collect($props['report']['rows'])->firstWhere('code', '6400')['balanceDebit']);
        $this->assertNull(collect($props['report']['rows'])->firstWhere('priorResult', true));
    }

    public function test_statement_swaps_inverted_dates(): void
    {
        $eur = $this->moneyAccount($this->hold);
        $this->expense($eur, '100', ['date' => '2026-01-10'])->assertSessionHasNoErrors();
        $this->expense($eur, '40', ['date' => '2026-03-10'])->assertSessionHasNoErrors();

        $props = $this->props(route('finance.reports.statement', ['entity' => $this->hold->id, 'account' => $eur->gl_account_id, 'from' => '2026-01-31', 'to' => '2026-01-01']));
        $this->assertSame(['from' => '2026-01-01', 'to' => '2026-01-31', 'corrections' => false], $props['filters']);
        $this->assertSame('0', $props['report']['opening']);
        $this->assertSame('-100', $props['report']['closing']);
    }

    public function test_oversized_amounts_are_validation_errors(): void
    {
        $eur = $this->moneyAccount($this->hold);
        $usd = $this->moneyAccount($this->hold, 'USD');

        // 21 integer digits do not fit numeric(38,18).
        $this->expense($eur, '123456789012345678901')->assertSessionHasErrors(['amount' => 'The amount is too large.']);
        // 20 digits fit the amount, but the converted value would not.
        $this->expense($usd, '99999999999999999999', ['rate' => '100'])->assertSessionHasErrors(['lines' => 'The amount is too large.']);
        // An explicit rate above 10^12 is a typo.
        $this->expense($usd, '10', ['rate' => '1000000000000'])->assertSessionHasErrors(['rate' => 'The exchange rate is too large.']);
        $this->assertSame(0, JournalEntry::query()->count());

        // The largest storable amount still posts.
        $this->expense($eur, '99999999999999999999.99')->assertSessionHasNoErrors();
        $this->assertTrue(JournalEntry::query()->sole()->isPosted());
    }

    public function test_explicit_rate_with_more_than_18_decimals_is_rounded_or_refused(): void
    {
        $usd = $this->moneyAccount($this->hold, 'USD');

        $this->expense($usd, '10', ['rate' => '0.0000000000000000001'])->assertSessionHasErrors(['rate' => 'The exchange rate must be greater than zero.']);
        $this->expense($usd, '10', ['rate' => '0.9216589861751152074'])->assertSessionHasNoErrors();
        // 10 × 0.921658986175115207 (rounded to 18 dp) = 9.22 EUR.
        $this->assertSame('9.22', rtrim(rtrim((string) JournalEntry::query()->sole()->lines()->first()?->debit, '0'), '.'));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function commaDecimals(): array
    {
        return [
            'below one' => ['0,925', '0.925'],
            'negative below one' => ['-0,123', '-0.123'],
            'short fraction' => ['12,5', '12.5'],
            'dot' => ['1250.50', '1250.50'],
        ];
    }

    #[DataProvider('commaDecimals')]
    public function test_comma_decimals_below_one_are_accepted(string $typed, string $expected): void
    {
        $this->assertSame($expected, (string) app(OperationSupport::class)->decimal($typed, 'x'));
    }

    /** @return array<string, array{0: string}> */
    public static function ambiguousNumbers(): array
    {
        return ['thousands' => ['1,000'], 'negative thousands' => ['-12,345'], 'european' => ['1.000,50']];
    }

    #[DataProvider('ambiguousNumbers')]
    public function test_thousands_separators_are_still_refused(string $typed): void
    {
        $this->expectException(LedgerException::class);
        app(OperationSupport::class)->decimal($typed, 'x');
    }

    public function test_comma_rate_below_one_posts(): void
    {
        $usd = $this->moneyAccount($this->hold, 'USD');
        $this->expense($usd, '100', ['rate' => '0,925'])->assertSessionHasNoErrors();
        $this->assertSame('92.5', rtrim(rtrim((string) JournalEntry::query()->sole()->lines()->first()?->debit, '0'), '.'));
    }

    public function test_manual_rate_that_rounds_to_zero_or_is_huge_is_refused(): void
    {
        $owner = $this->owner();

        // 1 EUR = 10^19 units → EUR value 10^-19 would round to 0.
        $this->actingAs($owner)->post(route('finance.exchange-rates.store'), ['date' => self::D, 'currency_code' => 'GBP', 'per_eur' => '10000000000000000000'])
            ->assertSessionHasErrors('per_eur');
        // A tiny quote would make the EUR value overflow.
        $this->actingAs($owner)->post(route('finance.exchange-rates.store'), ['date' => self::D, 'currency_code' => 'GBP', 'per_eur' => '0.0000000000000000000001'])
            ->assertSessionHasErrors(['per_eur' => 'This rate is out of range.']);
        $this->assertFalse(ExchangeRate::query()->where('currency_code', 'GBP')->exists());

        // Large but sane quotes still save.
        $this->actingAs($owner)->post(route('finance.exchange-rates.store'), ['date' => self::D, 'currency_code' => 'GBP', 'per_eur' => '1000000'])
            ->assertSessionHasNoErrors();
        $this->assertSame('0.000001', rtrim((string) ExchangeRate::query()->where('currency_code', 'GBP')->value('eur_value'), '0'));
    }

    public function test_mcp_manual_rate_refuses_zero_value_and_accepts_quotes_above_64(): void
    {
        $owner = $this->owner();

        OnseServer::actingAs($owner)->tool(SetExchangeRatesTool::class, ['items' => [['date' => self::D, 'currency' => 'GBP', 'per_eur' => '10000000000000000000']]])
            ->assertSee('"ok":0');
        OnseServer::actingAs($owner)->tool(SetExchangeRatesTool::class, ['items' => [['date' => self::D, 'currency' => 'GBP', 'per_eur' => '0.0000000000000000000001']]])
            ->assertSee('This rate is out of range.');
        $this->assertFalse(ExchangeRate::query()->where('currency_code', 'GBP')->exists());

        OnseServer::actingAs($owner)->tool(SetExchangeRatesTool::class, ['items' => [['date' => self::D, 'currency' => 'JPY', 'per_eur' => '161.50']]])
            ->assertSee('"ok":1');
        $this->assertTrue(ExchangeRate::query()->where('currency_code', 'JPY')->exists());
    }

    public function test_intercompany_above_the_limit_waits_for_an_approver(): void
    {
        $this->hold->forceFill(['expense_approval_threshold' => '1000'])->save();
        $sub = $this->entity('SUB', 'EUR');
        $holdEur = $this->moneyAccount($this->hold);
        $subEur = $this->moneyAccount($sub);
        $store = fn (Entity $from, MoneyAccount $fromAcc, Entity $to, MoneyAccount $toAcc, string $amount) => $this->actingAs($this->fin)
            ->post(route('finance.transactions.store', 'intercompany'), [
                'from_entity_id' => $from->id, 'to_entity_id' => $to->id, 'date' => self::D, 'description' => 'Funding',
                'from_account_id' => $fromAcc->id, 'to_account_id' => $toAcc->id, 'amount_from' => $amount, 'post' => true,
            ]);

        // 250 000 out of HOLD (limit 1 000) → both entries stay drafts.
        $store($this->hold, $holdEur, $sub, $subEur, '250000')->assertSessionHasNoErrors();
        $pair = JournalEntry::query()->where('type', JournalType::Intercompany)->orderBy('id')->get();
        $this->assertCount(2, $pair);
        $this->assertSame([false, false], $pair->map->isPosted()->all());
        [$sender, $receiver] = [$pair->firstWhere('entity_id', $this->hold->id), $pair->firstWhere('entity_id', $sub->id)];
        $this->assertTrue(app(Approvals::class)->needsApproval($sender));
        $this->assertFalse(app(Approvals::class)->needsApproval($receiver));

        // The creator cannot post the pair, even from the receiving side.
        $this->actingAs($this->fin)->post(route('finance.transactions.post', $receiver))->assertSessionHasErrors('post');
        $this->assertSame([false, false], $pair->map->fresh()->map->isPosted()->all());

        // Another finance user (approve in all entities) posts both together.
        $this->actingAs($this->userWithRole(SystemRole::Finance))->post(route('finance.transactions.post', $receiver))->assertSessionHasNoErrors();
        $this->assertSame([true, true], $pair->map->fresh()->map->isPosted()->all());

        // Money flowing into HOLD is not limited by HOLD's threshold.
        $store($sub, $subEur, $this->hold, $holdEur, '5000')->assertSessionHasNoErrors();
        $this->assertSame(4, JournalEntry::query()->where('status', 'posted')->count());
    }

    public function test_same_currency_intercompany_amounts_must_match(): void
    {
        $sub = $this->entity('SUB', 'USD');
        $holdUsd = $this->moneyAccount($this->hold, 'USD');
        $subUsd = $this->moneyAccount($sub, 'USD');

        $this->actingAs($this->fin)->post(route('finance.transactions.store', 'intercompany'), [
            'from_entity_id' => $sub->id, 'to_entity_id' => $this->hold->id, 'date' => self::D, 'description' => 'x',
            'from_account_id' => $subUsd->id, 'to_account_id' => $holdUsd->id, 'amount_from' => '1000', 'amount_to' => '900', 'post' => true,
        ])->assertSessionHasErrors('amount_to');
        $this->assertSame(0, JournalEntry::query()->count());

        [$a, $b] = app(RecordIntercompanyTransfer::class)->handle([
            'from_entity_id' => $sub->id, 'to_entity_id' => $this->hold->id, 'date' => self::D, 'description' => 'x',
            'from_account_id' => $subUsd->id, 'to_account_id' => $holdUsd->id, 'amount_from' => '1000', 'amount_to' => '1000',
        ], $this->fin, post: true);
        $this->assertTrue($a->isPosted() && $b->isPosted());
    }

    public function test_zero_balance_needs_no_reporting_rate(): void
    {
        $gbp = $this->moneyAccount($this->hold, 'GBP');
        $usd = $this->moneyAccount($this->hold, 'USD');
        $today = CarbonImmutable::parse(self::D);

        $rows = app(Balances::class)->forAccounts(MoneyAccount::query()->whereKey([$gbp->id, $usd->id])->get(), $today, 'EUR');
        $this->assertSame('0', $rows[$gbp->id]['reporting']);

        // A non-zero balance without a rate is still flagged (null).
        $this->rate('GBP', '1.17', self::D);
        $this->expense($gbp, '10')->assertSessionHasNoErrors();
        ExchangeRate::query()->where('currency_code', 'GBP')->delete();
        app(ExchangeRates::class)->flush();
        $rows = app(Balances::class)->forAccounts(MoneyAccount::query()->whereKey([$gbp->id])->get(), $today, 'EUR');
        $this->assertNull($rows[$gbp->id]['reporting']);

        $props = $this->props(route('finance.money-accounts.index'));
        $this->assertTrue($props['totals']['incomplete']);
    }

    public function test_empty_foreign_account_does_not_mark_totals_incomplete(): void
    {
        $this->moneyAccount($this->hold, 'GBP'); // no GBP rate at all
        $props = $this->props(route('finance.money-accounts.index'));
        $this->assertFalse($props['totals']['incomplete']);
    }
}
