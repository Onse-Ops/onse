<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Ledger\Money;
use App\Models\Entity;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\User;
use App\Modules\Module;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('payroll-status')]
#[IsReadOnly]
#[Description('Recent payroll runs: month, entity, status, net pay and what is still to pay per currency, and how many people are fully paid.')]
class PayrollStatusTool extends OnseTool
{
    public function modules(): array
    {
        return [Module::Payroll];
    }

    protected function run(Request $request, User $user): Response
    {
        $runs = PayrollRun::query()->with(['entity:id,code', 'lines.paymentItems.payment'])
            ->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::PayrollView)->select('id'))
            ->orderByDesc('period')->limit(12)->get();

        return $this->json($runs->map(function (PayrollRun $r) {
            $by = [];
            $paidPeople = [];
            $people = [];
            foreach ($r->lines as $l) {
                /** @var PayrollLine $l */
                $paid = $l->paymentItems->filter(fn ($i) => $i->payment->reversed_at === null)->reduce(fn (BigDecimal $c, $i) => $c->plus((string) $i->settled), BigDecimal::zero());
                $by[$l->currency_code] ??= ['net' => BigDecimal::zero(), 'open' => BigDecimal::zero()];
                $by[$l->currency_code]['net'] = $by[$l->currency_code]['net']->plus($l->net());
                $by[$l->currency_code]['open'] = $by[$l->currency_code]['open']->plus($l->net()->minus($paid));
                $people[$l->person_id] = true;
                if ($l->net()->minus($paid)->isLessThanOrEqualTo(0)) {
                    $paidPeople[$l->person_id] ??= true;
                } else {
                    $paidPeople[$l->person_id] = false;
                }
            }
            $fullyPaid = count(array_filter($paidPeople));

            return [
                'id' => $r->id, 'entity' => $r->entity->code, 'month' => $r->label(), 'status' => $r->status->value, 'people' => count($people),
                // Approved runs: how far the payments got.
                'people_fully_paid' => $fullyPaid, 'fully_paid' => $people !== [] && $fullyPaid === count($people),
                'totals' => collect($by)->map(fn ($v, $c) => ['currency' => $c, 'net' => Money::str($v['net']), 'to_pay' => Money::str($v['open'])])->values(),
            ];
        })->values()->all());
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
