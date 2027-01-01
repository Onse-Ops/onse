<?php

namespace App\Actions\Holding;

use App\Ledger\LedgerException;
use App\Models\Entity;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\Holding\HoldingLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Remove an entity that never got anything into the books.
 *
 * Entities are otherwise never deleted (set their status instead). An entity
 * with no journal entries (posted or draft) and no people, shares, officers,
 * budgets, payroll, equity or agreements goes with everything it only had set
 * up: the auto-installed chart, periods and numbering, group membership,
 * access grants, P&L alerts, and its wallets (synced transfers included) and
 * money accounts and payment cards — as long as no bank import, commitment or
 * payroll payment uses those accounts.
 */
final class DeleteEntity
{
    /**
     * Every column referencing entities. REMOVED rows go with the entity, in
     * this order; BLOCKING ones must be empty. A test checks this covers every
     * foreign key to entities, so new tables can't slip by.
     *
     * @var list<array{string, string}>
     */
    public const REMOVED = [
        ['posting_rules', 'entity_id'],    // versions and shares cascade
        ['wallet_rules', 'entity_id'],
        ['bank_rules', 'entity_id'],
        ['payment_cards', 'entity_id'],
        ['wallets', 'entity_id'],          // tokens and synced transfers cascade
        ['money_accounts', 'entity_id'],
        ['gl_accounts', 'entity_id'],
        ['accounting_periods', 'entity_id'],
        ['journal_sequences', 'entity_id'],
        ['entity_group_entity', 'entity_id'],
        ['role_assignments', 'entity_id'],
        ['sso_group_mappings', 'entity_id'],
        ['pnl_alerts', 'entity_id'],
        ['tax_rates', 'entity_id'],
        ['invoice_counters', 'entity_id'],
        ['holidays', 'entity_id'],
        ['calendar_events', 'entity_id'],
        ['entity_notes', 'entity_id'],
    ];

    /** @var list<array{string, string}> */
    public const BLOCKING = [
        ['journal_entries', 'entity_id'],
        ['commitments', 'entity_id'],
        ['budget_amounts', 'entity_id'],
        ['entity_ownerships', 'entity_id'],
        ['entity_ownerships', 'owner_entity_id'],
        ['entity_officers', 'entity_id'],
        ['engagements', 'entity_id'],
        ['agreements', 'entity_id'],
        ['payroll_runs', 'entity_id'],
        ['equity_plans', 'entity_id'],
        ['entity_documents', 'entity_id'],  // files: remove them first
        ['counterparty_documents', 'entity_id'],  // contracts with counterparties
        ['person_documents', 'entity_id'],  // KYC kept for the record
        ['compliance_requests', 'entity_id'],
        ['gl_accounts', 'counterpart_entity_id'],
        ['invoices', 'entity_id'],
        ['invoices', 'partner_entity_id'],
        ['time_off_requests', 'entity_id'],
    ];

    /** Blocking tables whose screens are gone while their module is off. */
    private const MODULES = [
        'commitments' => Module::Commitments,
        'budget_amounts' => Module::Budgets,
        'entity_ownerships' => Module::Structure,
        'entity_officers' => Module::Structure,
        'engagements' => Module::Employment,
        'time_off_requests' => Module::Employment,
        'agreements' => Module::Agreements,
        'payroll_runs' => Module::Payroll,
        'equity_plans' => Module::Equity,
        'compliance_requests' => Module::Compliance,
        'invoices' => Module::Invoicing,
    ];

    /** Tables whose rows would keep one of the entity's money accounts in use. */
    private const ACCOUNT_USERS = ['bank_imports', 'bank_import_rows', 'commitments', 'payroll_payments', 'payroll_refunds'];

    /** Why the entity can't be deleted, or null when it can. */
    public function blocker(Entity $entity): ?string
    {
        foreach (self::BLOCKING as [$table, $column]) {
            if (DB::table($table)->where($column, $entity->id)->exists()) {
                $module = self::MODULES[$table] ?? null;
                if ($module !== null && ! Modules::on($module)) {
                    return __('This entity has records in a part that is turned off (:module), so it can only be archived: set its status to Dormant or Liquidated.', ['module' => $module->label()]);
                }

                return __('This entity already has records (entries or drafts, people, shareholdings, officers, budgets, payroll or agreements), so it can only be archived: set its status to Dormant or Liquidated.');
            }
        }

        $accounts = DB::table('money_accounts')->where('entity_id', $entity->id)->select('id');
        foreach (self::ACCOUNT_USERS as $table) {
            if (DB::table($table)->whereIn('money_account_id', $accounts)->exists()) {
                return __('One of its accounts has a bank import, commitment or payroll payment, so the entity can only be archived: set its status to Dormant or Liquidated.');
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
            foreach (self::REMOVED as [$table, $column]) {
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
