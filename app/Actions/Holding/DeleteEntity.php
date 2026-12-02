<?php

namespace App\Actions\Holding;

use App\Ledger\LedgerException;
use App\Models\Entity;
use App\Support\Holding\HoldingLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Remove an entity created by mistake — only while nothing hangs off it.
 *
 * Entities are otherwise never deleted (set their status instead). What an
 * empty entity still has is setup: its auto-installed chart, periods and
 * numbering, group membership, access grants and generated P&L alerts. Those
 * go with it; anything recorded (entries, accounts, wallets, people, shares,
 * officers, budgets, payroll, equity, agreements…) blocks the delete.
 */
final class DeleteEntity
{
    /**
     * Every column referencing entities, as table => column. Setup rows are
     * removed with the entity; the rest must be empty. A test checks this
     * covers every foreign key to entities, so new tables can't slip by.
     */
    public const SETUP = [
        'gl_accounts' => 'entity_id',
        'accounting_periods' => 'entity_id',
        'journal_sequences' => 'entity_id',
        'entity_group_entity' => 'entity_id',
        'role_assignments' => 'entity_id',
        'sso_group_mappings' => 'entity_id',
        'pnl_alerts' => 'entity_id',
    ];

    /** @var list<array{string, string}> */
    public const BLOCKING = [
        ['journal_entries', 'entity_id'],
        ['money_accounts', 'entity_id'],
        ['wallets', 'entity_id'],
        ['wallet_rules', 'entity_id'],
        ['recurring_templates', 'entity_id'],
        ['budget_amounts', 'entity_id'],
        ['entity_ownerships', 'entity_id'],
        ['entity_ownerships', 'owner_entity_id'],
        ['entity_officers', 'entity_id'],
        ['engagements', 'entity_id'],
        ['agreements', 'entity_id'],
        ['payroll_runs', 'entity_id'],
        ['equity_plans', 'entity_id'],
        ['gl_accounts', 'counterpart_entity_id'],
    ];

    /** Why the entity can't be deleted, or null when it can. */
    public function blocker(Entity $entity): ?string
    {
        foreach (self::BLOCKING as [$table, $column]) {
            if (DB::table($table)->where($column, $entity->id)->exists()) {
                return __('This entity already has records (entries, accounts, wallets, people, shareholdings, officers, budgets, payroll or agreements), so it can only be archived: set its status to Dormant or Liquidated.');
            }
        }

        if (DB::table('integrations')->whereNotNull('entity_ids')->whereJsonContains('entity_ids', $entity->id)->exists()) {
            return __('An integration is limited to this entity. Change or revoke it first.');
        }

        return null;
    }

    /** The model's own activity log records the deletion. */
    public function handle(Entity $entity): void
    {
        DB::transaction(function () use ($entity) {
            HoldingLock::acquire();
            $entity = Entity::query()->whereKey($entity->id)->lockForUpdate()->firstOrFail();

            if (($reason = $this->blocker($entity)) !== null) {
                throw new LedgerException($reason, 'entity');
            }

            // Children before parents: chart rows point at their parent account.
            DB::table('gl_accounts')->where('entity_id', $entity->id)->update(['parent_id' => null]);
            foreach (self::SETUP as $table => $column) {
                DB::table($table)->where($column, $entity->id)->delete();
            }
            $logo = $entity->logo_path;
            $entity->delete();

            if ($logo !== null) {
                DB::afterCommit(fn () => Storage::disk(config('filesystems.documents'))->delete($logo));
            }
        });
    }
}
