<?php

namespace App\Ledger;

use App\Models\Entity;
use App\Models\GlAccount;
use App\Modules\Edition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Installs and looks up an entity's chart of accounts.
 */
final class ChartOfAccounts
{
    /**
     * Create any template accounts the entity is missing (idempotent; never
     * changes accounts that already exist).
     */
    /**
     * @param  list<string>|null  $only  limit to these template codes (null = the whole template)
     */
    public static function ensureFor(Entity $entity, ?array $only = null): void
    {
        $edition = Edition::current();
        $accounts = $edition->pnlTemplate()['accounts'];

        // One audit entry for the installation, not one per account.
        $created = activity()->withoutLogging(fn () => DB::transaction(function () use ($entity, $only, $edition, $accounts) {
            $count = 0;
            $existing = GlAccount::query()->where('entity_id', $entity->id)->pluck('id', 'code');
            $pnl = Schema::hasTable('pnl_lines') ? DB::table('pnl_lines')->pluck('id', 'code') : collect();

            foreach ($edition->chartTemplate() as $row) {
                if ($existing->has($row['code']) || ($only !== null && ! in_array($row['code'], $only, true))) {
                    continue;
                }

                $account = GlAccount::query()->create([
                    'entity_id' => $entity->id,
                    'parent_id' => isset($row['parent']) ? $existing[$row['parent']] ?? null : null,
                    'code' => $row['code'],
                    'name' => $row['name'],
                    'type' => $row['type'],
                    'system_key' => $row['key'] ?? null,
                    'is_intercompany' => $row['ic'] ?? false,
                    'is_postable' => $row['postable'] ?? true,
                    'pnl_line_id' => $pnl[$accounts[$row['code']] ?? ''] ?? null,
                ]);

                $existing[$row['code']] = $account->id;
                $count++;
            }

            return $count;
        }));

        if ($created > 0) {
            activity('finance')->performedOn($entity)->event('chart_installed')
                ->withProperties(['accounts' => $created])->log('chart_installed');
        }
    }

    /** A system account (e.g. 'fx_gain_loss'); installs the chart if needed. */
    public static function system(Entity $entity, string $key): GlAccount
    {
        $find = fn () => GlAccount::query()->where('entity_id', $entity->id)->where('system_key', $key)->whereNull('counterpart_entity_id')->first();

        $account = $find();
        if ($account === null) {
            self::ensureFor($entity);
            $account = $find();
        }

        if ($account === null) {
            throw new LedgerException(__('The chart of accounts of :entity has no :key account.', ['entity' => $entity->code, 'key' => $key]));
        }

        return $account;
    }

    /**
     * The intercompany receivable/payable account of $entity towards
     * $counterpart, created on first use under 1400 / 2400.
     */
    public static function intercompany(Entity $entity, Entity $counterpart, bool $receivable): GlAccount
    {
        $key = $receivable ? 'ic_receivable' : 'ic_payable';

        $existing = GlAccount::query()->where('entity_id', $entity->id)->where('system_key', $key)->where('counterpart_entity_id', $counterpart->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        $parent = self::system($entity, $receivable ? 'ic_receivables' : 'ic_payables');

        return self::createChild($parent, ($receivable ? __('Due from :code', ['code' => $counterpart->code], 'en') : __('Due to :code', ['code' => $counterpart->code], 'en')), [
            'system_key' => $key,
            'counterpart_entity_id' => $counterpart->id,
        ]);
    }

    /**
     * Add a postable account under $parent with the next free code
     * (1100 → 1101, 1102 …).
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function createChild(GlAccount $parent, string $name, array $attributes = []): GlAccount
    {
        return DB::transaction(function () use ($parent, $name, $attributes) {
            GlAccount::query()->whereKey($parent->id)->lockForUpdate()->first();

            $codes = GlAccount::query()->where('entity_id', $parent->entity_id)->pluck('code')->flip();
            // A header added by hand may be called "OPEX" or "0100": OPEX-1, 0100-1 …
            $numeric = (string) (int) $parent->code === $parent->code;
            $code = fn (int $i): string => $numeric ? (string) ((int) $parent->code + $i) : substr($parent->code, 0, 26).'-'.$i;
            $next = 1;
            while ($codes->has($code($next))) {
                $next++;
            }

            return GlAccount::query()->create([
                'entity_id' => $parent->entity_id,
                'parent_id' => $parent->id,
                'code' => $code($next),
                'name' => $name,
                'type' => $parent->type->value,
                'is_postable' => true,
                'pnl_line_id' => $parent->pnl_line_id,
                ...$attributes,
            ]);
        });
    }
}
