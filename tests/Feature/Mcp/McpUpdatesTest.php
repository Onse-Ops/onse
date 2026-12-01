<?php

namespace Tests\Feature\Mcp;

use App\Audit\Audit;
use App\Enums\SystemRole;
use App\Mcp\Servers\OnseServer;
use App\Mcp\Tools\DraftAgreementsTool;
use App\Mcp\Tools\RecentActivityTool;
use App\Mcp\Tools\ReferenceDataTool;
use App\Mcp\Tools\SetExchangeRatesTool;
use App\Mcp\Tools\UpsertPeopleTool;
use App\Models\Agreement;
use App\Models\AgreementTemplate;
use App\Models\Currency;
use App\Models\Entity;
use App\Models\ExchangeRate;
use App\Models\Person;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class McpUpdatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_rates_can_be_quoted_against_another_currency(): void
    {
        $owner = $this->owner();
        foreach (['USDT', 'RUB'] as $code) {
            Currency::query()->updateOrCreate(['code' => $code], ['name' => $code, 'kind' => $code === 'USDT' ? 'stablecoin' : 'fiat', 'is_active' => true]);
        }
        ExchangeRate::query()->create(['currency_code' => 'USDT', 'date' => '2026-11-03', 'eur_value' => '0.9', 'source' => 'manual']);

        OnseServer::actingAs($owner)->tool(SetExchangeRatesTool::class, ['items' => [
            ['date' => '2026-11-03', 'currency' => 'RUB', 'per_eur' => '90,0', 'base' => 'usdt'],
        ]])->assertSee('"ok":1');

        // 1 USDT = 90 RUB, 1 USDT = 0.9 EUR → 1 RUB = 0.01 EUR.
        $value = BigDecimal::of(ExchangeRate::query()->where('currency_code', 'RUB')->whereDate('date', '2026-11-03')->value('eur_value'));
        $this->assertSame('0.0100', (string) $value->toScale(4, RoundingMode::HalfUp));
    }

    public function test_agreements_are_drafted_from_a_template_with_fill_values(): void
    {
        $owner = $this->owner();
        $entity = Entity::factory()->create(['code' => 'ALPHA', 'governing_law' => 'England and Wales']);
        Person::factory()->create(['legal_name' => 'Jane Doe', 'email' => 'jane@acme.com']);
        AgreementTemplate::query()->create(['name' => 'NDA', 'type' => 'nda', 'body' => '<p>{{person.legal_name}} on {{fill.project_name}} under {{entity.governing_law}}, at {{fill.place}}.</p>']);

        OnseServer::actingAs($owner)->tool(ReferenceDataTool::class)->assertSee('"fill":["project_name","place"]');
        OnseServer::actingAs($owner)->tool(DraftAgreementsTool::class, ['items' => [
            ['entity' => 'ALPHA', 'person' => 'jane@acme.com', 'type' => 'nda', 'title' => 'NDA Jane', 'template' => 'nda', 'fields' => ['project_name' => 'Atlas']],
        ]])->assertSee('"ok":1')->assertSee('fill.place');

        $agreement = Agreement::query()->sole();
        $this->assertStringContainsString('Jane Doe on Atlas under England and Wales', (string) $agreement->body_html);
        $this->assertSame(['project_name' => 'Atlas'], $agreement->fields);
        $this->assertSame($entity->id, $agreement->entity_id);

        OnseServer::actingAs($owner)->tool(DraftAgreementsTool::class, ['items' => [
            ['entity' => 'ALPHA', 'person' => 'jane@acme.com', 'type' => 'nda', 'title' => 'X', 'template' => 'Missing'],
        ]])->assertSee('No active agreement template');
    }

    public function test_people_get_tax_residency_and_activity_is_readable(): void
    {
        $owner = $this->owner();
        OnseServer::actingAs($owner)->tool(UpsertPeopleTool::class, ['items' => [
            ['legal_name' => 'Ivan Petrenko', 'email' => 'ivan@acme.com', 'tax_residency' => 'pt', 'emergency_contact' => 'Olena, +351…'],
        ]])->assertSee('"ok":1');
        $person = Person::query()->where('email', 'ivan@acme.com')->sole();
        $this->assertSame('PT', $person->tax_residency);
        $this->assertSame('Olena, +351…', $person->emergency_contact);

        $this->actingAs($owner);
        Audit::log('roles_changed', $owner);
        OnseServer::actingAs($owner)->tool(RecentActivityTool::class, ['area' => 'people'])->assertSee('Ivan Petrenko')->assertDontSee('roles_changed');

        // An employee only reads what concerns them.
        $employee = $this->userWithRole(SystemRole::Employee);
        OnseServer::actingAs($employee)->tool(RecentActivityTool::class)->assertDontSee('Ivan Petrenko');
    }
}
