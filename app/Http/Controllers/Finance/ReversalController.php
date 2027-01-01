<?php

namespace App\Http\Controllers\Finance;

use App\Audit\ActivityRecord;
use App\Enums\JournalType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\Money;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\User;
use App\Support\CurrentEntity;
use App\Support\Like;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The corrections register: every reversal next to the entry it cancels,
 * who reversed it, when, why and from where (web, AI assistant, payroll).
 * The transaction list hides these pairs; this is where they are reviewed.
 */
class ReversalController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinanceView), 403);

        $visible = $user->access()->entityIdsWith(Permission::FinanceView);
        $entityId = $request->integer('entity') ?: CurrentEntity::id($request);
        if ($entityId && ! $user->can(Permission::FinanceView->value, $entityId)) {
            $entityId = null;
        }
        $filters = [
            'entity' => $entityId,
            'from' => $this->date($request->query('from')),
            'to' => $this->date($request->query('to')),
            'search' => trim((string) $request->query('search', '')),
        ];

        $page = JournalEntry::query()
            ->where('type', JournalType::Reversal)
            ->whereNotNull('reversal_of_id')
            ->with(['entity:id,code,functional_currency', 'lines:id,journal_entry_id,debit', 'creator:id,name',
                'reversalOf' => fn ($q) => $q->with(['lines:id,journal_entry_id,debit,amount,currency_code', 'creator:id,name'])])
            ->when($visible !== null, fn ($q) => $q->whereIn('entity_id', $visible))
            ->when($filters['entity'], fn ($q, $id) => $q->where('entity_id', $id))
            ->when($filters['from'], fn ($q, $d) => $q->whereDate('date', '>=', $d))
            ->when($filters['to'], fn ($q, $d) => $q->whereDate('date', '<=', $d))
            ->when($filters['search'] !== '', fn ($q) => $q->where(function ($w) use ($filters) {
                // The reason lives in the reversal's description; the original's words find it too.
                Like::orWhereContains($w, 'description', $filters['search']);
                Like::orWhereContains($w, 'number', $filters['search']);
                $w->orWhereHas('reversalOf', function ($o) use ($filters) {
                    $o->where(function ($x) use ($filters) {
                        Like::orWhereContains($x, 'description', $filters['search']);
                        Like::orWhereContains($x, 'number', $filters['search']);
                    });
                });
            }))
            ->orderByDesc('date')->orderByDesc('id')
            ->paginate(50)
            ->withQueryString();

        // Where each reversal was made: the audit line of the original records it.
        $via = ActivityRecord::query()
            ->where('event', 'journal_reversed')
            ->where('subject_type', (new JournalEntry)->getMorphClass())
            ->whereIn('subject_id', collect($page->items())->pluck('reversal_of_id'))
            ->pluck('via', 'subject_id');

        $page->through(function (JournalEntry $r) use ($via) {
            $o = $r->reversalOf;
            $source = $o?->meta['source'] ?? null;

            return [
                'id' => $r->id,
                'number' => $r->number,
                'date' => $r->date->toDateString(),
                'entity' => $r->entity->code,
                'currency' => $r->entity->functional_currency,
                'total' => Money::str($r->lines->reduce(fn (BigDecimal $s, JournalLine $l) => $s->plus($l->debit), BigDecimal::zero())),
                'reason' => $this->reason($r),
                'reversedBy' => $r->creator?->name,
                'reversedAt' => $r->created_at?->toIso8601String(),
                'via' => $source === 'payroll' ? 'payroll' : ($via[$r->reversal_of_id] ?? null),
                'isIntercompany' => $r->group_uuid !== null,
                'original' => $o ? [
                    'id' => $o->id,
                    'number' => $o->number,
                    'date' => $o->date->toDateString(),
                    'description' => $o->description,
                    'typeLabel' => $o->type->label(),
                    'createdBy' => $o->creator?->name,
                    'original' => $this->foreign($o, $r->entity->functional_currency),
                ] : null,
            ];
        });

        return Inertia::render('finance/reversals', [
            'entries' => $page,
            'filters' => $filters,
            'entities' => Entity::query()->accessibleBy($user, Permission::FinanceView)->orderBy('code')->get(['id', 'code']),
        ]);
    }

    /**
     * The stated reason: kept in meta since it got its own field; older
     * reversals carry it after the dash in "Reversal of N — reason".
     */
    private function reason(JournalEntry $r): ?string
    {
        $reason = $r->meta['reason'] ?? null;
        if (! is_string($reason) || $reason === '') {
            $parts = explode(' — ', (string) $r->description, 2);
            $reason = $parts[1] ?? null;
        }

        // Reasons the app writes itself are stored in English; show them in the reader's language.
        if ($reason === null || $reason === '') {
            return null;
        }
        $translated = __($reason);

        return is_string($translated) ? $translated : $reason;
    }

    /** What was actually paid, when it was in another currency than the books. */
    /** @return array{amount: string, currency: string}|null */
    private function foreign(JournalEntry $e, string $currency): ?array
    {
        $line = $e->lines->first(fn (JournalLine $l) => $l->currency_code !== $currency && BigDecimal::of($l->debit)->isPositive());

        return $line ? ['amount' => Money::str($e->debitedIn($line->currency_code)), 'currency' => $line->currency_code] : null;
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value)->toDateString();
        } catch (Throwable) {
            return null;
        }
    }
}
