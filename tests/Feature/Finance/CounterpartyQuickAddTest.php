<?php

namespace Tests\Feature\Finance;

use App\Enums\SystemRole;
use App\Models\Counterparty;

class CounterpartyQuickAddTest extends LedgerTestCase
{
    public function test_quick_add_from_a_form_returns_the_new_counterparty(): void
    {
        $finance = $this->userWithRole(SystemRole::Finance);

        $response = $this->actingAs($finance)->postJson(route('finance.counterparties.store'), [
            'name' => 'Figma', 'kind' => 'vendor', 'website' => 'figma.com', 'login' => 'billing@onse.example',
        ]);

        $response->assertCreated()->assertJsonPath('name', 'Figma');
        $figma = Counterparty::query()->sole();
        $this->assertSame('https://figma.com', $figma->website);
        $this->assertSame('billing@onse.example', $figma->login);

        // Duplicates come back as field errors the dialog can show.
        $this->actingAs($finance)->postJson(route('finance.counterparties.store'), ['name' => 'Figma', 'kind' => 'vendor'])
            ->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->actingAs($this->userWithRole(SystemRole::Hr))->postJson(route('finance.counterparties.store'), ['name' => 'X', 'kind' => 'vendor'])
            ->assertForbidden();
    }
}
