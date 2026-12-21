<?php

namespace App\Audit;

use App\Models\Person;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Runs before every activity is saved (LogActivityAction::beforeLogging):
 * stamps area, entity, request and channel, snapshots a readable label of
 * the subject (it may be deleted later) and links the people concerned.
 *
 * Explicit calls may steer it with properties `entity_id` and `person_ids`.
 */
final class AuditTagger
{
    public const CONTEXT_REQUEST = 'audit.request';

    public const CONTEXT_VIA = 'audit.via';

    public function tag(ActivityRecord $activity): void
    {
        $subject = $activity->subject_type !== null ? $activity->subject : null;
        $scope = AuditScope::resolve($subject instanceof Model ? $subject : null, $activity->log_name, $activity->event);

        $props = $activity->properties?->toArray() ?? [];
        $activity->area ??= $scope['area'];
        $activity->entity_id ??= isset($props['entity_id']) && is_numeric($props['entity_id']) ? (int) $props['entity_id'] : $scope['entityId'];
        $activity->request_id ??= Context::getHidden(self::CONTEXT_REQUEST);
        $activity->via ??= Context::getHidden(self::CONTEXT_VIA) ?? (app()->runningInConsole() ? 'system' : 'web');
        $activity->subject_label ??= $subject instanceof Model ? self::label($subject) : null;

        $own = $scope['own'];
        foreach ((array) ($props['person_ids'] ?? []) as $id) {
            if (is_numeric($id)) {
                $own[] = (int) $id;
            }
        }
        $people = array_fill_keys($scope['related'], false);
        foreach ($own as $id) {
            $people[$id] = true;
        }
        $activity->pendingPeople = $people;
    }

    /** A readable name for the subject, at the time it happened. */
    public static function label(Model $subject): ?string
    {
        // Raw columns only: getAttribute() would treat a same-named method
        // (e.g. PayrollRun::label()) as a relation and throw.
        $c = $subject->getAttributes();
        $entityCode = fn (?int $id) => $id ? DB::table('entities')->where('id', $id)->value('code') : null;
        $personName = fn (?int $id) => $id ? (string) (Person::query()->whereKey($id)->value('legal_name') ?? '') : '';
        $label = match ($subject->getTable()) {
            'journal_entries' => trim(($c['number'] ?? '').' '.Str::limit((string) ($c['description'] ?? ''), 60)),
            'payroll_runs' => trim(($entityCode(isset($c['entity_id']) ? (int) $c['entity_id'] : null) ?? '').' '.substr((string) ($c['period'] ?? ''), 0, 7)),
            'payroll_lines', 'person_documents', 'equity_grants', 'agreement_signers', 'time_off_requests' => $personName(isset($c['person_id']) ? (int) $c['person_id'] : null) ?: ($c['name'] ?? null),
            'compensations' => trim(($c['amount'] ?? '').' '.($c['currency_code'] ?? '')) ?: null,
            'exchange_rates' => trim(($c['currency_code'] ?? '').' '.substr((string) ($c['date'] ?? ''), 0, 10)),
            'accounting_periods' => trim(($entityCode(isset($c['entity_id']) ? (int) $c['entity_id'] : null) ?? '').' '.substr((string) ($c['month'] ?? ''), 0, 7)),
            'wallet_transactions' => trim(($c['amount'] ?? '').' '.($c['currency_code'] ?? '')),
            'bank_import_rows' => trim(substr((string) ($c['date'] ?? ''), 0, 10).' '.($c['amount'] ?? '').' '.Str::limit((string) ($c['description'] ?? ''), 40)),
            'payroll_payments', 'payroll_refunds' => substr((string) ($c['date'] ?? $c['created_at'] ?? ''), 0, 10) ?: null,
            'attachments' => $c['original_name'] ?? null,
            'commitments' => $c['description'] ?? null,
            'persons' => $c['legal_name'] ?? null,
            default => null,
        };
        if (filled($label)) {
            return Str::limit((string) $label, 190, '…');
        }

        foreach (['name', 'title', 'label', 'code', 'group', 'email', 'legal_name'] as $attribute) {
            if (filled($c[$attribute] ?? null) && is_scalar($c[$attribute])) {
                return Str::limit((string) $c[$attribute], 190, '…');
            }
        }

        return null;
    }
}
