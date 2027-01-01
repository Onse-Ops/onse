<?php

namespace App\People;

use App\Enums\AgreementStatus;
use App\Models\AgreementSigner;
use App\Models\Person;
use App\Models\PersonDocument;
use App\Modules\Module;
use App\Modules\Modules;

/**
 * Where a person is in onboarding, for the directory: their profile, a
 * verified ID, approved payout details and agreements waiting for their
 * signature — and whose move it is (the person, or HR).
 *
 * Applies to people who work for us (an engagement that hasn't ended) or
 * can sign in; a shareholder or officer alone has nothing to onboard.
 */
final class Onboarding
{
    /**
     * identity: missing | unverified | verified; payout: missing | pending |
     * approved, null while employment is off; waitingOn: person | hr | null (nothing left). Null when
     * onboarding doesn't apply to them.
     *
     * @return array{profile: array{done: int, total: int}, identity: string, payout: string|null, toSign: int, waitingOn: string|null}|null
     */
    public static function for(Person $person, bool $working): ?array
    {
        if (! $working && $person->user_id === null) {
            return null;
        }

        $profile = ProfileCompleteness::for($person);

        $ids = $person->documents()->general()->get()->filter(fn (PersonDocument $d) => $d->type->provesIdentity() && ! $d->isExpired());
        $identity = $ids->isEmpty() ? 'missing' : ($ids->contains(fn (PersonDocument $d) => $d->verified_at !== null) ? 'verified' : 'unverified');

        $payout = ! Modules::on(Module::Employment) ? null : ($person->payout_pending !== null ? 'pending' : (self::filled($person->payout_details) ? 'approved' : 'missing'));

        $toSign = ! Modules::on(Module::Agreements) ? 0 : AgreementSigner::query()->where('person_id', $person->id)->whereNull('signed_at')
            ->whereHas('agreement', fn ($q) => $q->whereIn('status', [AgreementStatus::Sent, AgreementStatus::PartiallySigned]))
            ->count();

        $onPerson = ! $profile['complete'] || $identity === 'missing' || $payout === 'missing' || $toSign > 0;
        $onHr = $identity === 'unverified' || $payout === 'pending';

        return [
            'profile' => ['done' => $profile['done'], 'total' => $profile['total']],
            'identity' => $identity,
            'payout' => $payout,
            'toSign' => $toSign,
            'waitingOn' => $onPerson ? 'person' : ($onHr ? 'hr' : null),
        ];
    }

    /** @param  array<string, string|null>|null  $details */
    private static function filled(?array $details): bool
    {
        return $details !== null && array_filter($details, fn ($v) => is_string($v) && trim($v) !== '') !== [];
    }
}
