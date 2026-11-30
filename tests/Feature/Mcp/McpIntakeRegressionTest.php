<?php

namespace Tests\Feature\Mcp;

use App\Enums\SystemRole;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\AddEngagementsTool;
use App\Mcp\Tools\UpsertCounterpartiesTool;
use App\Models\Compensation;
use App\Models\Counterparty;
use App\Models\Engagement;
use Tests\Feature\Finance\LedgerTestCase;

/** Assistant imports must be safe to retry and store blanks as NULL (data-intake QA). */
class McpIntakeRegressionTest extends LedgerTestCase
{
    public function test_counterparty_blank_fields_are_null(): void
    {
        $finance = $this->userWithRole(SystemRole::Finance);
        OnseServer::actingAs($finance)->tool(UpsertCounterpartiesTool::class, ['items' => [
            ['name' => 'Figma, Inc.', 'kind' => 'vendor', 'country' => '', 'email' => '  ', 'tax_id' => '', 'website' => ' ', 'notes' => ''],
            ['name' => 'Hetzner', 'country' => 'de', 'email' => 'billing@hetzner.com'],
        ]])->assertSee('"ok":2');

        $figma = Counterparty::query()->where('name', 'Figma, Inc.')->sole();
        $this->assertNull($figma->country);
        $this->assertNull($figma->email);
        $this->assertNull($figma->tax_id);
        $this->assertNull($figma->website);
        $this->assertNull($figma->notes);

        // A blank cell on a later sheet does not wipe what is known.
        OnseServer::actingAs($finance)->tool(UpsertCounterpartiesTool::class, ['items' => [['name' => 'hetzner', 'country' => '', 'email' => '']]])->assertSee('"action":"updated"');
        $hetzner = Counterparty::query()->where('name', 'Hetzner')->sole();
        $this->assertSame('DE', $hetzner->country);
        $this->assertSame('billing@hetzner.com', $hetzner->email);
    }

    public function test_rerunning_a_roster_does_not_duplicate_engagements_or_pay(): void
    {
        $this->entity('HOLD');
        $owner = $this->owner();
        $items = [
            ['entity' => 'HOLD', 'person_name' => 'Olena Kovalenko', 'person_email' => 'Olena@Example.com', 'type' => 'employment', 'title' => 'Head of Finance', 'start_date' => '2026-01-01',
                'pay' => ['amount' => '4500.00', 'currency' => 'eur', 'period' => 'monthly']],
            ['entity' => 'HOLD', 'person_name' => 'John Smith', 'person_email' => 'john@example.com', 'type' => 'contractor', 'title' => 'Backend developer', 'start_date' => '2026-03-01', 'fte' => 0.5,
                'pay' => ['amount' => '40', 'currency' => 'USD', 'period' => 'hourly', 'payout_method' => 'crypto']],
        ];
        OnseServer::actingAs($owner)->tool(AddEngagementsTool::class, ['items' => $items])->assertSee('"ok":2')->assertSee('"action":"created"');

        // Agent retry: same roster.
        OnseServer::actingAs($owner)->tool(AddEngagementsTool::class, ['items' => $items])->assertSee('"ok":2')->assertSee('"action":"existing"')->assertSee('"pay_action":"existing"');
        $this->assertSame(2, Engagement::query()->count());
        $this->assertSame(2, Compensation::query()->count());

        // A corrected roster updates the job in place; a status the sheet doesn't give is kept.
        $john = Engagement::query()->where('type', 'contractor')->sole();
        $john->update(['status' => 'ended', 'end_date' => '2026-10-31']);
        $fix = [...$items[1], 'title' => 'Senior backend developer', 'department' => 'Engineering'];
        unset($fix['pay'], $fix['fte']);
        OnseServer::actingAs($owner)->tool(AddEngagementsTool::class, ['items' => [$fix]])->assertSee('"action":"updated"');
        $john->refresh();
        $this->assertSame('Senior backend developer', $john->title);
        $this->assertSame('Engineering', $john->department);
        $this->assertSame('ended', $john->status->value);
        $this->assertSame(2, Engagement::query()->count());

        // Different pay on the same day still overlaps: refused, not silently added.
        $raise = [...$items[0], 'pay' => ['amount' => '5000', 'currency' => 'EUR']];
        OnseServer::actingAs($owner)->tool(AddEngagementsTool::class, ['items' => [$raise]])->assertSee('overlaps');
        $this->assertSame(2, Compensation::query()->count());
    }
}
