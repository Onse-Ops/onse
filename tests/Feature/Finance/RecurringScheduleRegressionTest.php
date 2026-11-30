<?php

namespace Tests\Feature\Finance;

use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\RecurringTemplate;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

/** Recurring templates: pause/resume, end date, frequency changes (data-intake QA). */
class RecurringScheduleRegressionTest extends LedgerTestCase
{
    private Entity $e;

    private MoneyAccount $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->e = $this->entity();
        $this->bank = $this->moneyAccount($this->e);
        $this->actingAs($this->owner());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function today(string $d): void
    {
        Carbon::setTestNow($d.' 06:00:00');
        CarbonImmutable::setTestNow($d.' 06:00:00');
    }

    /** @return array<string, mixed> */
    private function payload(array $over = []): array
    {
        return [
            'entity_id' => $this->e->id, 'type' => 'expense', 'money_account_id' => $this->bank->id,
            'category_id' => $this->account($this->e, '6500')->id, 'amount' => '1234.56', 'description' => 'Office rent',
            'every_months' => 1, 'next_date' => '2026-01-31', ...$over,
        ];
    }

    private function template(array $over = []): RecurringTemplate
    {
        $this->post(route('finance.recurring.store'), $this->payload($over))->assertSessionHasNoErrors();

        return RecurringTemplate::query()->latest('id')->firstOrFail();
    }

    /** @return list<string> */
    private function dates(): array
    {
        return JournalEntry::query()->orderBy('date')->get()->map(fn (JournalEntry $e) => $e->date->toDateString())->all();
    }

    public function test_resuming_skips_the_paused_months_and_keeps_month_end(): void
    {
        $this->today('2026-02-01');
        $t = $this->template();
        $this->artisan('recurring:run')->assertSuccessful(); // Jan 31
        $this->put(route('finance.recurring.update', $t), $this->payload(['next_date' => '2026-02-28', 'is_active' => false]))->assertSessionHasNoErrors();

        $this->today('2026-05-15');
        $this->put(route('finance.recurring.update', $t), $this->payload(['next_date' => '2026-02-28', 'is_active' => true]))->assertSessionHasNoErrors();
        $this->assertSame('2026-05-31', $t->fresh()->next_date->toDateString());
        $this->artisan('recurring:run')->assertSuccessful();
        $this->assertSame(['2026-01-31'], $this->dates());

        $this->today('2026-07-01');
        $this->artisan('recurring:run')->assertSuccessful();
        $this->assertSame(['2026-01-31', '2026-05-31', '2026-06-30'], $this->dates());
    }

    public function test_template_past_its_end_date_is_finished_at_once(): void
    {
        $this->today('2026-03-01');
        $t = $this->template(['end_date' => '2026-03-15']);
        $this->artisan('recurring:run')->assertSuccessful();
        $this->assertSame(['2026-01-31', '2026-02-28'], $this->dates());
        $this->assertFalse($t->fresh()->is_active);
        $this->get(route('finance.recurring.index'))->assertInertia(fn ($p) => $p->where('templates.0.finished', true));

        // Saving one whose next date is already past the end finishes it too.
        $u = $this->template(['next_date' => '2026-04-30', 'end_date' => '2026-04-30']);
        $this->assertTrue($u->is_active);
        $this->today('2026-05-02');
        $this->put(route('finance.recurring.update', $u), $this->payload(['next_date' => '2026-04-30', 'end_date' => '2026-04-30', 'is_active' => false]))->assertSessionHasNoErrors();
        $this->put(route('finance.recurring.update', $u), $this->payload(['next_date' => '2026-04-30', 'end_date' => '2026-04-30', 'is_active' => true]))->assertSessionHasNoErrors();
        $this->assertFalse($u->fresh()->is_active); // resumed → May 31, past the end
    }

    public function test_changing_frequency_keeps_the_anchor_day(): void
    {
        $this->today('2026-02-10');
        $t = $this->template();
        $this->artisan('recurring:run')->assertSuccessful(); // Jan 31 → next Feb 28
        $this->put(route('finance.recurring.update', $t), $this->payload(['every_months' => 3, 'next_date' => '2026-02-28']))->assertSessionHasNoErrors();
        $this->assertSame('2026-02-28', $t->fresh()->next_date->toDateString());

        $this->today('2026-09-01');
        $this->artisan('recurring:run')->assertSuccessful();
        $this->assertSame(['2026-01-31', '2026-02-28', '2026-05-31', '2026-08-31'], $this->dates());
        $this->assertSame('2026-11-30', $t->fresh()->next_date->toDateString());

        // An explicitly chosen next date is the new anchor.
        $this->put(route('finance.recurring.update', $t), $this->payload(['every_months' => 1, 'next_date' => '2026-09-15']))->assertSessionHasNoErrors();
        $this->today('2026-10-20');
        $this->artisan('recurring:run')->assertSuccessful();
        $this->assertSame(['2026-09-15', '2026-10-15'], array_slice($this->dates(), -2));
    }
}
