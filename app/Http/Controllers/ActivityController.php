<?php

namespace App\Http\Controllers;

use App\Audit\ActivityFeed;
use App\Audit\ActivityRecord;
use App\Enums\Permission;
use App\Models\Agreement;
use App\Models\BudgetVersion;
use App\Models\Commitment;
use App\Models\Compensation;
use App\Models\Counterparty;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\EquityGrant;
use App\Models\JournalEntry;
use App\Models\PayrollLine;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\PersonDocument;
use App\Models\RecurringTemplate;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The activity log: every change, scoped to what the reader may see
 * (ActivityFeed). Filters narrow it to an area, entity, person, user or
 * one object (?subject=PayrollRun:12).
 */
class ActivityController extends Controller
{
    /** Subjects that can be filtered by (and their morph classes). */
    private const SUBJECTS = [
        'PayrollRun' => PayrollRun::class, 'JournalEntry' => JournalEntry::class, 'Agreement' => Agreement::class,
        'Entity' => Entity::class, 'EquityGrant' => EquityGrant::class, 'BudgetVersion' => BudgetVersion::class, 'Person' => Person::class,
        'Counterparty' => Counterparty::class, 'Commitment' => Commitment::class,
    ];

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $areas = ActivityFeed::areas($user);

        $subject = null;
        if (preg_match('/^([A-Za-z]+):(\d+)$/', (string) $request->query('subject'), $m) && isset(self::SUBJECTS[$m[1]])) {
            $subject = ['type' => $m[1], 'id' => (int) $m[2]];
        }
        $filters = [
            'area' => in_array($request->query('area'), $areas, true) ? $request->query('area') : null,
            'entity' => $request->integer('entity') ?: null,
            'causer' => $request->integer('causer') ?: null,
            'person' => $request->integer('person') ?: null,
            'event' => $request->filled('event') ? Str::limit((string) $request->query('event'), 64, '') : null,
            'from' => $this->date($request->query('from')),
            'to' => $this->date($request->query('to')),
            'q' => $request->filled('q') ? Str::limit(trim((string) $request->query('q')), 100, '') : null,
            'subject' => $subject ? $subject['type'].':'.$subject['id'] : null,
        ];

        $query = ActivityRecord::query();
        ActivityFeed::scope($query, $user);
        $this->filter($query, $filters, $subject);

        $page = $query->with(['causer', 'subject'])->latest('id')->paginate(50)->withQueryString();
        $people = ActivityFeed::people(array_map(fn ($a) => (int) $a->id, $page->items()));

        return Inertia::render('activity/index', [
            'activities' => $page->through(fn (ActivityRecord $a) => self::present($user, $a, $people[$a->id] ?? [])),
            'filters' => $filters,
            'areas' => $areas,
            'staff' => $areas !== [],
            'entities' => $areas === [] ? [] : Entity::query()->accessibleBy($user, Permission::EntitiesView)->orderBy('code')->get(['id', 'code', 'name']),
            'users' => $areas === [] ? [] : User::query()->humans()->orderBy('name')->get(['id', 'name']),
            'personName' => $filters['person'] ? Person::query()->whereKey($filters['person'])->value('legal_name') : null,
            'subjectLabel' => $subject ? $this->subjectName($user, $subject) : null,
        ]);
    }

    /**
     * The latest lines for one reader (portal card, person page).
     *
     * @return list<array<string, mixed>>
     */
    public static function recent(User $user, ?int $personId = null, int $limit = 10, bool $mine = false): array
    {
        $query = ActivityRecord::query();
        ActivityFeed::scope($query, $user);
        if ($mine) {
            // What they did, and what concerns them.
            $own = $user->person?->id;
            $query->where(fn ($w) => $w->where(fn ($c) => $c->where('causer_type', (new User)->getMorphClass())->where('causer_id', $user->id))
                ->when($own, fn ($w2) => $w2->orWhereExists(fn ($p) => $p->from('activity_log_people')
                    ->whereColumn('activity_log_people.activity_id', 'activity_log.id')->where('activity_log_people.person_id', $own))));
        } elseif ($personId !== null) {
            $query->whereExists(fn ($p) => $p->from('activity_log_people')->whereColumn('activity_log_people.activity_id', 'activity_log.id')
                ->where('activity_log_people.person_id', $personId));
        }
        $rows = $query->with(['causer', 'subject'])->latest('id')->limit($limit)->get();
        $people = ActivityFeed::people($rows->pluck('id')->map(fn ($id) => (int) $id)->all());

        return array_values($rows->map(fn (ActivityRecord $a) => self::present($user, $a, $people[$a->id] ?? []))->all());
    }

    /**
     * @param  array<int, bool>  $people
     * @return array<string, mixed>
     */
    public static function present(User $user, ActivityRecord $a, array $people): array
    {
        $full = ActivityFeed::readsFully($user, $a, $people);
        $own = ! $full && ActivityFeed::ownDetail($user, $people);
        $changes = $a->attribute_changes?->toArray();
        $properties = collect($a->properties?->toArray() ?? [])->except(['entity_id', 'person_ids'])->all();
        if ($own) {
            $changes = $changes ? ActivityFeed::withoutHrNotes($changes) : null;
            $properties = ActivityFeed::withoutHrNotes($properties);
        }

        return [
            'id' => $a->id,
            'at' => $a->created_at?->toIso8601String(),
            'area' => $a->area,
            'event' => $a->event ?? $a->description,
            'via' => $a->via,
            'request' => $a->request_id,
            'causer' => $a->causer instanceof User ? ['id' => $a->causer->id, 'name' => $a->causer->name] : null,
            'actorLabel' => $a->causer === null && isset($properties['signer']) ? (string) $properties['signer'] : null,
            'subject' => $a->subject_type ? [
                'type' => class_basename($a->subject_type),
                'id' => $a->subject_id,
                'label' => $a->subject_label ?? self::fallbackLabel($a),
                'url' => $full ? self::url($a->subject) : null,
                'deleted' => $a->subject === null,
            ] : null,
            'entity' => $a->entity_id,
            'detail' => $full || $own,
            'changes' => $full || $own ? $changes : null,
            'properties' => $full || $own ? ($properties ?: null) : null,
        ];
    }

    private static function fallbackLabel(ActivityRecord $a): ?string
    {
        $email = $a->properties?->get('email');

        return is_string($email) ? $email : null;
    }

    private static function url(?Model $s): ?string
    {
        $col = fn (string $k) => $s?->getAttribute($k);
        // The page is gone while its module is off.
        $module = match (true) {
            $s instanceof PayrollRun, $s instanceof PayrollLine, $s instanceof PayrollPayment => Module::Payroll,
            $s instanceof Agreement => Module::Agreements,
            $s instanceof EquityGrant => Module::Equity,
            $s instanceof BudgetVersion => Module::Budgets,
            default => null,
        };
        if ($module !== null && ! Modules::on($module)) {
            return null;
        }

        return match (true) {
            $s instanceof Person => route('persons.show', $s->getKey()),
            $s instanceof PersonDocument => route('persons.show', $col('person_id')),
            $s instanceof Engagement => route('persons.show', $col('person_id')),
            $s instanceof Compensation => ($pid = Engagement::query()->whereKey($col('engagement_id'))->value('person_id')) ? route('persons.show', $pid) : null,
            $s instanceof JournalEntry => route('finance.transactions.show', $s->getKey()),
            $s instanceof PayrollRun => route('payroll.show', $s->getKey()),
            $s instanceof PayrollLine, $s instanceof PayrollPayment => route('payroll.show', $col('payroll_run_id')),
            $s instanceof Agreement => route('people.agreements.show', $s->getKey()),
            $s instanceof Entity => route('holding.entities.show', $s->getKey()),
            $s instanceof EquityGrant => route('equity.grants.show', $s->getKey()),
            $s instanceof BudgetVersion => route('budgets.show', $s->getKey()),
            $s instanceof Counterparty => route('finance.counterparties.show', $s->getKey()),
            default => null,
        };
    }

    /**
     * @param  Builder<ActivityRecord>  $query
     * @param  array<string, mixed>  $f
     * @param  array{type: string, id: int}|null  $subject
     */
    private function filter(Builder $query, array $f, ?array $subject): void
    {
        $query
            ->when($f['area'], fn ($q, $area) => $q->where('area', $area))
            ->when($f['entity'], fn ($q, $id) => $q->where('entity_id', $id))
            ->when($f['causer'], fn ($q, $id) => $q->where('causer_type', (new User)->getMorphClass())->where('causer_id', $id))
            ->when($f['event'], fn ($q, $event) => $q->where('event', $event))
            ->when($f['from'], fn ($q, $d) => $q->where('created_at', '>=', $d.' 00:00:00'))
            ->when($f['to'], fn ($q, $d) => $q->where('created_at', '<=', $d.' 23:59:59'))
            ->when($f['person'], fn ($q, $id) => $q->whereExists(fn ($p) => $p->from('activity_log_people')
                ->whereColumn('activity_log_people.activity_id', 'activity_log.id')->where('activity_log_people.person_id', $id)))
            ->when($f['q'], fn ($q, $term) => $q->where(function ($w) use ($term) {
                Like::orWhereContains($w, 'subject_label', $term);
                Like::orWhereContains($w, 'event', $term);
            }));

        if ($subject !== null) {
            $class = self::SUBJECTS[$subject['type']];
            $query->where(function ($w) use ($class, $subject) {
                $w->where(fn ($s) => $s->where('subject_type', (new $class)->getMorphClass())->where('subject_id', $subject['id']));
                // A payroll's history includes its lines and payments.
                if ($class === PayrollRun::class) {
                    foreach ([PayrollLine::class, PayrollPayment::class] as $child) {
                        $w->orWhere(fn ($s) => $s->where('subject_type', (new $child)->getMorphClass())
                            ->whereIn('subject_id', $child::query()->where('payroll_run_id', $subject['id'])->select('id')));
                    }
                }
                // Lines from when it was a recurring template (same id).
                if ($class === Commitment::class) {
                    $w->orWhere(fn ($s) => $s->where('subject_type', (new RecurringTemplate)->getMorphClass())->where('subject_id', $subject['id']));
                }
                if ($class === Entity::class) {
                    $w->orWhere('entity_id', $subject['id']);
                }
            });
        }
    }

    /**
     * Its name, from the lines the reader may see.
     *
     * @param  array{type: string, id: int}  $subject
     */
    private function subjectName(User $user, array $subject): ?string
    {
        $class = self::SUBJECTS[$subject['type']];
        $query = ActivityRecord::query();
        ActivityFeed::scope($query, $user);
        $label = $query->where('subject_type', (new $class)->getMorphClass())->where('subject_id', $subject['id'])
            ->whereNotNull('subject_label')->latest('id')->value('subject_label');

        return is_string($label) ? $label : null;
    }

    private function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
    }
}
