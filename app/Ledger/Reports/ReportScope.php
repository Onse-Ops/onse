<?php

namespace App\Ledger\Reports;

use App\Enums\Permission;
use App\Models\Entity;
use App\Models\User;
use App\Support\CurrentEntity;
use App\Support\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Which entities an overview report covers: one entity in its own currency,
 * or (with reports.consolidated) every visible entity that is not liquidated,
 * in the reporting currency with intercompany accounts left out.
 */
final class ReportScope
{
    /** @param Collection<int, Entity> $entities */
    private function __construct(
        public readonly Collection $entities,
        public readonly bool $consolidated,
        public readonly string $currency,
        public readonly ?int $entityId,
    ) {}

    public static function from(Request $request): self
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinanceView), 403);

        $requested = $request->query('entity');
        $entityId = $requested === 'all' ? null : ((int) $requested ?: CurrentEntity::id($request));

        if ($entityId === null && ! $user->can(Permission::ReportsConsolidated->value)) {
            $entityId = Entity::query()->accessibleBy($user, Permission::FinanceView)->orderBy('code')->value('id');
            abort_if($entityId === null, 403);
        }

        if ($entityId === null) {
            $entities = Entity::query()->accessibleBy($user, Permission::FinanceView)->where('status', '!=', 'liquidated')->orderBy('code')->get();

            return new self($entities->toBase(), true, Settings::reportingCurrency(), null);
        }

        $entity = Entity::query()->whereKey($entityId)->firstOrFail();
        abort_unless($user->can(Permission::FinanceView->value, $entity), 403);

        return new self(collect([$entity]), false, $entity->functional_currency, $entity->id);
    }

    /**
     * A scope chosen elsewhere (e.g. by the P&L filters).
     *
     * @param  Collection<int, Entity>  $entities
     */
    public static function of(Collection $entities, bool $consolidated, string $currency): self
    {
        return new self($entities, $consolidated, $currency, $consolidated ? null : $entities->first()?->id);
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_values($this->entities->pluck('id')->map(fn ($id) => (int) $id)->all());
    }

    /**
     * SQL for the year-month of `e.date`.
     *
     * @return literal-string
     */
    public static function monthSql(): string
    {
        return DB::getDriverName() === 'pgsql' ? "to_char(e.date, 'YYYY-MM')" : "strftime('%Y-%m', e.date)";
    }
}
