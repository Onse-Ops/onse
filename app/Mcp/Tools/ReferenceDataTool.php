<?php

namespace App\Mcp\Tools;

use App\Documents\DocumentTypes;
use App\Enums\CompensationPeriod;
use App\Enums\CounterpartyKind;
use App\Enums\EngagementStatus;
use App\Enums\EngagementType;
use App\Enums\MoneyAccountType;
use App\Enums\OfficerRole;
use App\Enums\Permission;
use App\Enums\PersonDocumentType;
use App\Models\AgreementTemplate;
use App\Models\BudgetVersion;
use App\Models\Currency;
use App\Models\DocumentType;
use App\Models\PnlLine;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\People\AgreementRenderer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('reference-data')]
#[IsReadOnly]
#[Description('Allowed values for the write tools: currencies, P&L line codes, budget versions, and the choice lists (account types, engagement types, pay periods, officer roles, agreement types, counterparty kinds) and the agreement templates with the {{fill.*}} blanks each asks for. Call once before importing.')]
class ReferenceDataTool extends OnseTool
{
    /** List => the module whose tools use it. */
    private const MODULES = [
        'budget_versions' => Module::Budgets,
        'engagement_types' => Module::Employment,
        'engagement_statuses' => Module::Employment,
        'pay_periods' => Module::Employment,
        'officer_roles' => Module::Structure,
        'agreement_types' => Module::Agreements,
        'agreement_templates' => Module::Agreements,
        'equity_grant_types' => Module::Equity,
    ];

    protected function run(Request $request, User $user): Response
    {
        $values = fn (array $cases) => array_map(fn ($c) => $c->value, $cases);

        $lists = [
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->get(['code', 'name', 'kind'])->toArray(),
            'pnl_lines' => PnlLine::query()->ordered()->get()->map(fn (PnlLine $l) => ['code' => $l->code, 'name' => $l->name, 'kind' => $l->kind, 'type' => $l->type])->values(),
            'budget_versions' => ! $user->access()->canAnywhere(Permission::BudgetView) ? [] : BudgetVersion::query()->orderByDesc('year')->get()->map(fn (BudgetVersion $v) => ['id' => $v->id, 'year' => $v->year, 'name' => $v->name, 'status' => $v->status->value])->values(),
            'money_account_types' => $values(MoneyAccountType::cases()),
            'engagement_types' => $values(EngagementType::cases()),
            'engagement_statuses' => $values(EngagementStatus::cases()),
            'pay_periods' => $values(CompensationPeriod::cases()),
            'officer_roles' => $values(OfficerRole::cases()),
            'agreement_types' => DocumentTypes::keys(DocumentTypes::PEOPLE),
            // Names and where each type is offered (agreements with people, counterparties, company files).
            'document_types' => DocumentTypes::all()->filter(fn (DocumentType $t) => $t->archived_at === null)
                ->map(fn (DocumentType $t) => ['key' => $t->key, 'name' => $t->label(), 'for' => array_values(array_filter(DocumentTypes::AREAS, fn (string $a) => $t->offeredIn($a)))])->values(),
            'agreement_templates' => ! $user->access()->canAnywhere(Permission::AgreementsManage) ? [] : AgreementTemplate::query()->where('is_active', true)->orderBy('name')->get()
                ->map(fn (AgreementTemplate $t) => ['id' => $t->id, 'name' => $t->name, 'type' => $t->type, 'fill' => AgreementRenderer::fills($t->body)])->values(),
            'person_document_types' => $values(PersonDocumentType::cases()),
            'counterparty_kinds' => $values(CounterpartyKind::cases()),
            'transaction_types' => ['expense', 'income', 'transfer'],
            'equity_grant_types' => ['options', 'rsu', 'shares', 'phantom'],
        ];

        // Lists for tools that are not there while their module is off.
        $off = array_keys(array_filter(self::MODULES, fn (Module $m) => ! Modules::on($m)));

        return $this->json(array_diff_key($lists, array_flip($off)));
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
