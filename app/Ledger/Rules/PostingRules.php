<?php

namespace App\Ledger\Rules;

use App\Audit\Audit;
use App\Enums\JournalType;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Ledger\Operations\OperationSupport;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\PostingRule;
use App\Models\PostingRuleVersion;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Posting rules: who may use them, and the only place that writes them.
 * Changing one needs finance.journal_manual in its company; recording by one
 * needs finance.post there, or having it shared (then finance reviews it).
 */
final class PostingRules
{
    public function __construct(private readonly OperationSupport $support) {}

    /**
     * @param  array<string, mixed>  $data  name, description?, is_active?, approval_limit?, user_ids?, definition
     */
    public function save(User $user, Entity $entity, array $data, ?PostingRule $rule = null, ?int $basedOn = null): PostingRule
    {
        $isActive = (bool) ($data['is_active'] ?? true);
        $current = $rule?->current()->definition;
        // Accounts may have been closed since: an unchanged rule can still be
        // renamed, unshared or turned off, just not turned on again.
        $definition = $rule !== null && ! ($isActive && ! $rule->is_active) && self::plain($data['definition']) == self::plain($current)
            ? $current
            : RuleDefinition::check($entity, $data['definition']);
        $limit = null;
        if (filled($data['approval_limit'] ?? null)) {
            $limit = $this->support->amount($data['approval_limit'], 'approval_limit', $entity->functional_currency);
            if ($limit->isNegative()) {
                throw new LedgerException(__('Enter the amount without a minus sign.'), 'approval_limit');
            }
        }
        $userIds = array_values(array_unique(array_map(intval(...), $data['user_ids'] ?? [])));

        return DB::transaction(function () use ($user, $entity, $data, $rule, $basedOn, $definition, $limit, $userIds, $isActive) {
            if ($rule !== null) {
                $rule = PostingRule::query()->whereKey($rule->id)->lockForUpdate()->firstOrFail();
                if ($basedOn !== null && $basedOn !== $rule->version) {
                    throw new LedgerException(__('Someone else changed this rule meanwhile. Reload the page to see their version.'), 'definition');
                }
            }
            $known = $rule !== null ? $rule->sharedWith()->pluck('users.id')->map(fn ($id) => (int) $id)->all() : [];
            if (User::query()->humans()->whereIn('id', $userIds)->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $known))->count() !== count($userIds)) {
                throw new LedgerException(__('Choose people from the list.'), 'user_ids');
            }

            $changed = $rule === null || $rule->current()->definition != $definition;
            $rule ??= (new PostingRule)->forceFill(['entity_id' => $entity->id, 'created_by' => $user->id]);
            $rule->fill([
                'name' => trim($data['name']),
                'description' => filled($data['description'] ?? null) ? trim((string) $data['description']) : null,
                'is_active' => $isActive,
                'approval_limit' => $limit !== null ? (string) $limit : null,
                'version' => $rule->exists && $changed ? $rule->version + 1 : $rule->version,
            ])->save();
            if ($changed) {
                PostingRuleVersion::query()->create(['posting_rule_id' => $rule->id, 'version' => $rule->version, 'definition' => $definition, 'created_by' => $user->id]);
            }
            $sync = $rule->sharedWith()->sync($userIds);
            if ($sync['attached'] !== [] || $sync['detached'] !== []) {
                Audit::log('rule_shared', $rule, ['users' => User::query()->whereIn('id', $userIds)->orderBy('name')->pluck('name')->all()]);
            }

            return $rule;
        });
    }

    /** Empty texts arrive as null from a form. */
    private static function plain(mixed $value): mixed
    {
        return is_array($value) ? array_map(self::plain(...), $value) : ($value ?? '');
    }

    /** Only while nothing was recorded by it: entries point at their version. */
    public function delete(PostingRule $rule): void
    {
        DB::transaction(function () use ($rule) {
            PostingRule::query()->whereKey($rule->id)->lockForUpdate()->firstOrFail();
            if (self::entries($rule)->exists()) {
                throw new LedgerException(__('Entries were recorded by this rule, so it can only be turned off.'), 'rule');
            }
            $rule->delete();
        });
    }

    /** @return Builder<JournalEntry> */
    public static function entries(PostingRule $rule): Builder
    {
        return JournalEntry::query()->where('entity_id', $rule->entity_id)->where('type', JournalType::Rule)->where('meta->rule_id', $rule->id);
    }

    /** Whether $user may fill this rule's form in now. */
    public static function canUse(User $user, PostingRule $rule): bool
    {
        return Modules::on(Module::Accounting) && $rule->is_active && $user->is_active
            && ($user->can(Permission::FinancePost->value, $rule->entity_id) || $rule->sharedWith()->whereKey($user->id)->exists());
    }

    /**
     * Active rules $user can record by.
     *
     * @return Builder<PostingRule>
     */
    public static function usableBy(User $user): Builder
    {
        return PostingRule::query()->where('is_active', true)
            ->when(! Modules::on(Module::Accounting), fn ($q) => $q->whereRaw('1 = 0'))
            ->where(fn ($q) => $q
                ->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::FinancePost)->select('id'))
                ->orWhereHas('sharedWith', fn ($s) => $s->whereKey($user->id)))
            ->orderBy('name');
    }
}
