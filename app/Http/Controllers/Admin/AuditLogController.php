<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Activitylog\Models\Activity;

class AuditLogController extends Controller
{
    private const LOGS = ['auth', 'admin', 'rbac', 'finance'];

    public function __invoke(Request $request): Response
    {
        $filters = [
            'log' => in_array($request->query('log'), self::LOGS, true) ? $request->query('log') : null,
            'causer' => $request->integer('causer') ?: null,
            'event' => $request->filled('event') ? Str::limit((string) $request->query('event'), 64, '') : null,
        ];

        $activities = Activity::query()
            ->with(['causer', 'subject'])
            ->when($filters['log'], fn ($q, $log) => $q->where('log_name', $log))
            ->when($filters['causer'], fn ($q, $id) => $q->where('causer_type', (new User)->getMorphClass())->where('causer_id', $id))
            ->when($filters['event'], fn ($q, $event) => $q->where('event', $event))
            ->latest('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (Activity $a) => [
                'id' => $a->id,
                'at' => $a->created_at?->toIso8601String(),
                'log' => $a->log_name,
                'event' => $a->event,
                'description' => $a->description,
                'causer' => $a->causer instanceof User ? ['id' => $a->causer->id, 'name' => $a->causer->name] : null,
                'subject' => $a->subject_type ? [
                    'type' => class_basename($a->subject_type),
                    'id' => $a->subject_id,
                    'label' => $this->subjectLabel($a->subject),
                ] : null,
                'changes' => $a->attribute_changes,
                'properties' => $a->properties,
            ]);

        return Inertia::render('admin/audit-log/index', [
            'activities' => $activities,
            'filters' => $filters,
            'logs' => self::LOGS,
            'users' => User::query()->orderBy('name')->get(['id', 'name'])->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name]),
        ]);
    }

    private function subjectLabel(?Model $subject): ?string
    {
        if ($subject === null) {
            return null;
        }

        // Raw columns only: getAttribute() would treat a same-named method
        // (e.g. PayrollRun::label()) as a relation and throw.
        $columns = $subject->getAttributes();
        foreach (['name', 'title', 'label', 'code', 'group', 'email', 'legal_name'] as $attribute) {
            if (filled($columns[$attribute] ?? null) && is_scalar($columns[$attribute])) {
                return (string) $columns[$attribute];
            }
        }

        return null;
    }
}
