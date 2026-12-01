<?php

namespace App\Mcp\Tools;

use App\Audit\ActivityFeed;
use App\Audit\ActivityRecord;
use App\Audit\AuditScope;
use App\Enums\Permission;
use App\Http\Controllers\ActivityController;
use App\Mcp\Support\Resolve;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('recent-activity')]
#[IsReadOnly]
#[Description('The activity log, newest first: who changed what and when (posted entries, payroll approvals and payments, agreement signing, people records…). Only what the token\'s user may see. Filter by area, entity, person, event and dates.')]
class RecentActivityTool extends OnseTool
{
    protected function run(Request $request, User $user): Response
    {
        $data = $request->validate([
            'area' => ['nullable', 'in:'.implode(',', AuditScope::AREAS)],
            'entity' => ['nullable'],
            'person' => ['nullable'],
            'event' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'limit' => ['nullable', 'integer', 'between:1,100'],
        ]);

        $query = ActivityRecord::query();
        ActivityFeed::scope($query, $user);
        $entity = filled($data['entity'] ?? null) ? Resolve::entity($user, $data['entity'], Permission::EntitiesView) : null;
        $person = filled($data['person'] ?? null) ? Resolve::person($user, $data['person'], Permission::PeopleView) : null;
        $query
            ->when($data['area'] ?? null, fn ($q, $a) => $q->where('area', $a))
            ->when($entity, fn ($q, $e) => $q->where('entity_id', $e->id))
            ->when($person, fn ($q, $p) => $q->whereExists(fn ($x) => $x->from('activity_log_people')
                ->whereColumn('activity_log_people.activity_id', 'activity_log.id')->where('activity_log_people.person_id', $p->id)))
            ->when($data['event'] ?? null, fn ($q, $e) => $q->where('event', $e))
            ->when($data['from'] ?? null, fn ($q, $d) => $q->where('created_at', '>=', $d.' 00:00:00'))
            ->when($data['to'] ?? null, fn ($q, $d) => $q->where('created_at', '<=', $d.' 23:59:59'));

        $rows = $query->with(['causer', 'subject'])->latest('id')->limit((int) ($data['limit'] ?? 30))->get();
        $people = ActivityFeed::people($rows->pluck('id')->map(fn ($id) => (int) $id)->all());

        return $this->json($rows->map(function (ActivityRecord $a) use ($user, $people) {
            $row = ActivityController::present($user, $a, $people[$a->id] ?? []);

            return array_filter([
                'at' => $row['at'],
                'area' => $row['area'],
                'event' => $row['event'],
                'by' => $row['causer']['name'] ?? $row['actorLabel'] ?? ($row['via'] === 'system' ? 'system' : null),
                'via' => $row['via'],
                'subject' => $row['subject'] ? trim($row['subject']['type'].' '.($row['subject']['label'] ?? '#'.$row['subject']['id'])) : null,
                'url' => $row['subject']['url'] ?? null,
                'changes' => $row['changes'],
                'details' => $row['properties'],
            ], fn ($v) => $v !== null && $v !== []);
        })->values()->all());
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'area' => $schema->string()->enum(AuditScope::AREAS),
            'entity' => $schema->string()->description('Entity code, name or id'),
            'person' => $schema->string()->description('Email, exact name or id'),
            'event' => $schema->string()->description('e.g. journal_posted, paid, agreement_signed, updated'),
            'from' => $schema->string()->description('YYYY-MM-DD'),
            'to' => $schema->string()->description('YYYY-MM-DD'),
            'limit' => $schema->integer()->description('Default 30, at most 100'),
        ];
    }
}
