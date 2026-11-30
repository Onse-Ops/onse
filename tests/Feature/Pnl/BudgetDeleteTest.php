<?php

namespace Tests\Feature\Pnl;

use App\Models\BudgetAmount;
use App\Models\BudgetVersion;
use App\Models\PnlLine;
use Carbon\CarbonImmutable;
use Tests\Feature\Finance\LedgerTestCase;

class BudgetDeleteTest extends LedgerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-27 12:00'));
    }

    private function draft(): BudgetVersion
    {
        $e = $this->entity('HOLD');
        $this->post(route('budgets.store'), ['year' => 2026, 'name' => '2026'])->assertSessionHasNoErrors();
        $version = BudgetVersion::query()->sole();
        $line = PnlLine::query()->where('code', 'marketing')->sole();
        $this->put(route('budgets.save', $version), ['entity_id' => $e->id, 'cells' => [$line->id => ['2026-11' => '250']]])->assertSessionHasNoErrors();

        return $version;
    }

    public function test_a_draft_budget_is_deleted_with_its_amounts(): void
    {
        $this->actingAs($this->owner());
        $version = $this->draft();

        $this->delete(route('budgets.destroy', $version))->assertRedirect(route('budgets.index'))->assertSessionHasNoErrors();

        $this->assertNull($version->fresh());
        $this->assertSame(0, BudgetAmount::query()->count());
    }

    public function test_an_approved_budget_cannot_be_deleted(): void
    {
        $this->actingAs($this->owner());
        $version = $this->draft();
        $this->post(route('budgets.status', $version), ['status' => 'approved'])->assertSessionHasNoErrors();

        $this->delete(route('budgets.destroy', $version))->assertSessionHasErrors('status');

        $this->assertNotNull($version->fresh());
    }
}
