<?php

namespace Tests\Feature\Pnl;

use App\Enums\JournalType;
use App\Enums\SystemRole;
use App\Ledger\Ledger;
use App\Ledger\LineInput;
use App\Models\BudgetVersion;
use App\Models\Entity;
use App\Models\PnlLine;
use App\Models\Role;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Tests\Feature\Finance\LedgerTestCase;

/** Regressions from the Phase 6 review. */
class PnlReviewRegressionTest extends LedgerTestCase
{
    private function book(Entity $entity, string $debit, string $credit, string $amount, string $date = '2026-11-10', string $description = 'Test'): void
    {
        $ledger = app(Ledger::class);
        $c = $entity->functional_currency;
        $entry = $ledger->createDraft($entity, CarbonImmutable::parse($date), $description, JournalType::Manual, [
            new LineInput($this->account($entity, $debit), true, $c, BigDecimal::of($amount), BigDecimal::one()),
            new LineInput($this->account($entity, $credit), false, $c, BigDecimal::of($amount), BigDecimal::one()),
        ], null);
        $ledger->post($entry, null);
    }

    private function line(string $code): PnlLine
    {
        return PnlLine::query()->where('code', $code)->sole();
    }

    public function test_consolidated_views_only_cover_visible_entities(): void
    {
        $a = $this->entity('ALPHA');
        $b = $this->entity('BETA');
        $this->book($b, '6300', $this->moneyAccount($b)->glAccount->code, '77', description: 'Secret B memo');
        $role = Role::create(['name' => 'consolidated-only', 'label' => 'C']);
        $role->syncPermissions(['reports.consolidated']);
        $user = User::factory()->withRole($role)->create();
        $user->assignRole(SystemRole::Manager, $a);

        $this->actingAs($user->fresh())->get(route('pnl.matrix', ['year' => 2026, 'month' => 11]))
            ->assertInertia(fn ($p) => $p->where('matrix.columns.0.label', 'ALPHA')->where('matrix.columns.1.id', 'elimination'));
        $this->actingAs($user->fresh())->get(route('pnl.drill', ['entity' => 'all', 'cell_entity' => $b->id, 'year' => 2026, 'month' => 11, 'line' => $this->line('marketing')->id]))
            ->assertForbidden();
    }

    public function test_budget_follows_each_entitys_fiscal_year(): void
    {
        $april = $this->entity('APR');
        $april->update(['fiscal_year_start_month' => 4]);
        $this->actingAs($this->owner());
        $this->post(route('budgets.store'), ['year' => 2026, 'name' => 'FY26']);
        $this->post(route('budgets.store'), ['year' => 2027, 'name' => 'FY27']);
        $fy26 = BudgetVersion::query()->where('name', 'FY26')->sole();
        // February 2027 belongs to FY26 for an April fiscal year.
        $this->put(route('budgets.save', $fy26), ['entity_id' => $april->id, 'cells' => [$this->line('marketing')->id => ['2027-02' => '500']]])->assertSessionHasNoErrors();

        $this->get(route('pnl.index', ['entity' => $april->id, 'year' => 2027, 'month' => 2]))->assertInertia(function ($p) {
            $rows = collect($p->toArray()['props']['statement']['rows'])->keyBy('code');
            $this->assertSame('500', $rows['marketing']['budget']);
        });
    }

    public function test_export_writes_names_as_text(): void
    {
        $a = $this->entity('ALPHA');
        $this->actingAs($this->owner());
        $this->line('marketing')->update(['name' => '=HYPERLINK("http://x","y")']);

        $content = $this->get(route('pnl.export', ['entity' => $a->id, 'year' => 2026, 'month' => 11]))->streamedContent();
        $zip = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($zip, $content);
        $sheet = (string) file_get_contents("zip://{$zip}#xl/worksheets/sheet1.xml");
        $this->assertStringNotContainsString('<f>', $sheet);
    }

    public function test_spread_never_goes_negative(): void
    {
        $a = $this->entity('ALPHA');
        $this->actingAs($this->owner());
        $this->post(route('budgets.store'), ['year' => 2026, 'name' => 'B']);
        $v = BudgetVersion::query()->sole();

        $this->post(route('budgets.apply', $v), ['entity_id' => $a->id, 'action' => 'spread', 'pnl_line_id' => $this->line('office')->id, 'annual' => '0.06'])->assertSessionHasNoErrors();

        $amounts = $v->amounts()->pluck('amount')->map(fn ($x) => BigDecimal::of($x));
        $this->assertTrue($amounts->every(fn (BigDecimal $x) => ! $x->isNegative()));
        $this->assertSame('0.06', (string) $amounts->reduce(fn ($c, $x) => $c->plus($x), BigDecimal::zero())->toScale(2));
    }

    public function test_only_holding_wide_editors_create_versions(): void
    {
        $a = $this->entity('ALPHA');
        $this->actingAs($this->userWithRole(SystemRole::Manager, $a))->post(route('budgets.store'), ['year' => 2026, 'name' => 'Mine'])->assertForbidden();
    }
}
