<?php

namespace App\Compliance;

use App\Audit\Audit;
use App\Models\ComplianceRequest;
use App\Models\Entity;
use App\Models\Person;
use App\Models\PersonDocument;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Notifications\ComplianceDocumentsRequested;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Asks an officer or beneficial owner for what is missing or expired. Mailed
 * to their own login; at most once a day per company and person.
 */
final class ComplianceRequests
{
    public const COOLDOWN_HOURS = 24;

    public function __construct(private Parties $parties, private ComplianceReport $report) {}

    public function send(User $actor, Entity $entity, Person $person): ComplianceRequest
    {
        if (! ComplianceAccess::canManageCompany($actor, $entity)) {
            throw new AuthorizationException;
        }
        $party = collect($this->parties->of($entity->id))->first(fn (Party $p) => $p->personId === $person->id);
        if ($party === null) {
            throw ValidationException::withMessages(['person_id' => __('This person is not an officer or beneficial owner of the company.')]);
        }
        $person->loadMissing('user');
        if (! $this->report->canBeAsked($person)) {
            throw ValidationException::withMessages(['person_id' => __('This person has no active login. Upload their documents for them.')]);
        }

        $docs = PersonDocument::query()->where('person_id', $person->id)
            ->where(fn ($q) => $q->whereNull('entity_id')->orWhere('entity_id', $entity->id))->get();
        $missing = array_values(array_map(
            fn (array $r) => $r['key'],
            array_filter($this->report->requirements($party, $docs), fn (array $r) => in_array($r['status'], [ComplianceReport::MISSING, ComplianceReport::EXPIRED], true)),
        ));
        if ($missing === []) {
            throw ValidationException::withMessages(['person_id' => __('Nothing is missing: every document is on file.')]);
        }

        return DB::transaction(function () use ($actor, $entity, $person, $missing) {
            // One at a time per person, so two clicks can't send two mails.
            Person::query()->whereKey($person->id)->lockForUpdate()->first();
            $recent = ComplianceRequest::query()->where('entity_id', $entity->id)->where('person_id', $person->id)
                ->where('created_at', '>=', now()->subHours(self::COOLDOWN_HOURS))->exists();
            if ($recent) {
                throw ValidationException::withMessages(['person_id' => __('Already asked in the last 24 hours.')]);
            }

            $request = ComplianceRequest::query()->create([
                'entity_id' => $entity->id,
                'person_id' => $person->id,
                'requirements' => $missing,
                'requested_by_id' => $actor->id,
            ]);
            Audit::log('documents_requested', $request, [
                'entity_id' => $entity->id,
                'person_ids' => [$person->id],
                'requirements' => $missing,
            ], $actor, 'compliance');

            $user = $person->user;
            DB::afterCommit(fn () => $user?->notify((new ComplianceDocumentsRequested($request->load('entity')))->locale($user->locale ?? config('app.locale'))));

            return $request;
        });
    }

    /**
     * What companies asked this person for in the last 90 days that is still
     * missing or expired: for the person's own documents step.
     *
     * @return list<array{company: string, items: list<string>}>
     */
    public function openFor(Person $person): array
    {
        if (! Modules::on(Module::Compliance)) {
            return [];
        }

        $latest = ComplianceRequest::query()->with('entity:id,name')->where('person_id', $person->id)
            ->where('created_at', '>=', now()->subDays(90))->latest('id')->get()->unique('entity_id');

        $open = [];
        foreach ($latest as $request) {
            $party = collect($this->parties->of($request->entity_id))->first(fn (Party $p) => $p->personId === $person->id);
            if ($party === null) {
                continue;
            }
            $docs = PersonDocument::query()->where('person_id', $person->id)
                ->where(fn ($q) => $q->whereNull('entity_id')->orWhere('entity_id', $request->entity_id))->get();
            $items = array_values(array_map(fn (array $r) => $r['label'], array_filter(
                $this->report->requirements($party, $docs),
                fn (array $r) => in_array($r['key'], $request->requirements, true)
                    && in_array($r['status'], [ComplianceReport::MISSING, ComplianceReport::EXPIRED], true),
            )));
            if ($items !== []) {
                $open[] = ['company' => $request->entity->name, 'items' => $items];
            }
        }

        return $open;
    }
}
