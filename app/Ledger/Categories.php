<?php

namespace App\Ledger;

use App\Enums\AccountType;
use App\Models\Entity;
use App\Models\GlAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Income and spending categories for people who don't read a chart of
 * accounts: the postable P&L accounts, without codes and sides. Balance-sheet
 * accounts are edited in the chart (module accounting).
 */
final class Categories
{
    /** @return Builder<GlAccount> */
    public static function of(Entity $entity): Builder
    {
        return self::pnl($entity)->where('is_postable', true)->whereNull('counterpart_entity_id');
    }

    /** @return Builder<GlAccount> the headers a category can sit under */
    public static function groups(Entity $entity): Builder
    {
        return self::pnl($entity)->where('is_postable', false)->where('is_active', true);
    }

    /** Accounts the engine posts to must stay usable. */
    public static function canTurnOff(GlAccount $category): bool
    {
        return $category->system_key === null;
    }

    /** Add one under $group, with the next free code. */
    public static function add(GlAccount $group, string $name, int $lineId): GlAccount
    {
        return ChartOfAccounts::createChild($group, $name, ['pnl_line_id' => $lineId]);
    }

    public static function update(GlAccount $category, string $name, int $lineId, bool $active): void
    {
        DB::transaction(function () use ($category, $name, $lineId, $active) {
            $category->update(['name' => $name, 'is_active' => $active || ! self::canTurnOff($category)]);
            // One that counts with its parent keeps following it until another line is chosen.
            if (($category->pnl_line_id ?? $category->parent?->pnl_line_id) !== $lineId) {
                self::mapTo($category, $lineId);
            }
        });
    }

    /** Put an account on a P&L line (null = none), with the sub-accounts that follow it. */
    public static function mapTo(GlAccount $account, ?int $lineId): void
    {
        DB::transaction(function () use ($account, $lineId) {
            $account = GlAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $old = $account->pnl_line_id;
            $account->update(['pnl_line_id' => $lineId]);

            // Children follow their parent (config/pnl.php): sub-accounts that
            // still carry the parent's old line move with it; ones mapped on
            // purpose to another line keep theirs.
            $parents = [$account->id];
            while ($parents !== []) {
                $children = GlAccount::query()->whereIn('parent_id', $parents)
                    ->when($old === null, fn ($q) => $q->whereNull('pnl_line_id'), fn ($q) => $q->where('pnl_line_id', $old))
                    ->get();
                foreach ($children as $child) {
                    $child->update(['pnl_line_id' => $lineId]);
                }
                $parents = $children->modelKeys();
            }
        });
    }

    /** @return Builder<GlAccount> */
    private static function pnl(Entity $entity): Builder
    {
        return GlAccount::query()->where('entity_id', $entity->id)->whereIn('type', [AccountType::Revenue, AccountType::Expense]);
    }
}
