<?php

namespace App\People;

use App\Audit\Audit;
use App\Counterparties\CounterpartyDocuments;
use App\Enums\AgreementStatus;
use App\Ledger\LedgerException;
use App\Models\Agreement;
use App\Models\AgreementSigner;
use App\Models\SignatureEvent;
use App\Models\User;
use App\Notifications\AgreementUpdated;
use App\Notifications\SignatureCode;
use App\Notifications\SignatureRequested;
use App\Support\Pdf\PdfStamper;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * The simple electronic signature flow (PRD §7.3).
 *
 * send → each signer gets a personal link (only its SHA-256 is stored) →
 * view → request a one-time email code → sign (code + drawn/typed signature
 * + consent) → next signer (sequential) → everyone signed: final PDF with a
 * certificate and audit trail. Every step is a SignatureEvent with the
 * document fingerprint at that moment.
 */
final class Signing
{
    public const OTP_TTL_MINUTES = 10;

    public const OTP_MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly AgreementDocuments $documents,
        private readonly AgreementRenderer $renderer,
        private readonly CounterpartyDocuments $counterpartyDocuments,
    ) {}

    public function send(Agreement $agreement, User $user): Agreement
    {
        return DB::transaction(function () use ($agreement, $user) {
            /** @var Agreement $agreement */
            $agreement = Agreement::query()->whereKey($agreement->id)->lockForUpdate()->firstOrFail();

            if ($agreement->status !== AgreementStatus::Draft) {
                throw new LedgerException(__('Only drafts can be sent.'), 'agreement');
            }
            $signers = $agreement->signers()->get();
            if ($signers->isEmpty()) {
                throw new LedgerException(__('Add at least one signer.'), 'signers');
            }
            // Who signs here; the others already signed the uploaded file.
            [$outside, $inOnse] = $signers->partition(fn (AgreementSigner $s) => $s->signed_outside);
            $inOnse = $inOnse->values();
            if ($inOnse->isEmpty()) {
                throw new LedgerException(__('Everyone has already signed. Choose “Already signed” instead.'), 'signers');
            }
            if ($agreement->isWithCounterparty() && $agreement->isGenerated() && ! $signers->contains(fn (AgreementSigner $s) => $s->role === 'counterparty')) {
                // A contract we wrote is filed as theirs only once they sign it;
                // only an uploaded form may be signed by our side alone.
                throw new LedgerException(__('Add someone from the counterparty to sign.'), 'signers');
            }
            if (($missing = SignaturePlacements::signersWithoutSignature($agreement, $inOnse)) !== []) {
                throw new LedgerException(__('Place a signature box for :names, or remove all boxes to sign on the certificate.', ['names' => implode(', ', $missing)]), 'placements');
            }
            if (($agreement->placements ?? []) !== [] && ! app(PdfStamper::class)->available()) {
                throw new LedgerException(__('Signature boxes cannot be stamped on this server (qpdf is missing). Remove them to sign on the certificate.'), 'placements');
            }
            if ($inOnse->count() < $signers->count() && $agreement->isGenerated()) {
                throw new LedgerException(__('Only an uploaded PDF can already carry signatures.'), 'signers');
            }

            if ($agreement->body_html !== null && $this->renderer->unresolved($agreement->body_html) !== []) {
                // Merge fields typed into the text (or left for someone with
                // more rights) are filled now, with what the sender may see.
                $body = $this->renderer->render($agreement->body_html, $agreement, AgreementRenderer::withheldFor($user, $agreement));
                $this->renderer->record($agreement, $body);
                $agreement->forceFill(['body_html' => $body, 'document_path' => null, 'document_sha256' => null])->save();

                // A contract with blanks is not sent: the rest must be filled first.
                if (($missing = $this->renderer->unresolved($body)) !== []) {
                    throw new LedgerException(__('Fill in these fields before sending: :fields. Add the missing details (the person\'s profile, the engagement and pay), or replace these placeholders with text.', ['fields' => implode(', ', $missing)]), 'agreement');
                }
            }

            // Freeze the document now: what is signed is exactly what was sent.
            if ($agreement->body_html !== null && $agreement->document_path === null) {
                $this->documents->generateDocument($agreement);
            }
            if ($agreement->document_path === null) {
                throw new LedgerException(__('Upload the document or choose a template first.'), 'document');
            }

            $agreement->forceFill(['status' => $outside->isEmpty() ? AgreementStatus::Sent : AgreementStatus::PartiallySigned, 'sent_at' => now()])->save();
            $this->event($agreement, null, 'sent', null, ['by' => $user->id]);

            // Recorded as the sender said, never shown as e-signatures; no mail.
            foreach ($outside as $signer) {
                $signer->forceFill(['status' => 'signed', 'signed_at' => now(), 'signature_type' => 'outside', 'typed_name' => $signer->name])->save();
                $this->event($agreement, $signer, 'signed_outside', null, ['by' => $user->id]);
            }

            $first = $agreement->sequential ? $inOnse->take(1) : $inOnse;
            foreach ($first as $signer) {
                $this->invite($agreement, $signer);
            }

            activity('people')->causedBy($user)->performedOn($agreement)->event('agreement_sent')->log('agreement_sent');

            return $agreement;
        });
    }

    /**
     * An agreement signed before it reached Onse (paper, another tool): the
     * uploaded copy is recorded as signed on that date. The company side is
     * recorded, never shown as an e-signature; the person may be asked to
     * confirm through the usual link and code that this is what they signed.
     */
    public function record(Agreement $agreement, User $user, CarbonImmutable $signedOn, bool $askPerson): Agreement
    {
        return DB::transaction(function () use ($agreement, $user, $signedOn, $askPerson) {
            $agreement = $this->lockAgreement($agreement->id);

            if ($agreement->status !== AgreementStatus::Draft) {
                throw new LedgerException(__('Only drafts can be recorded as signed.'), 'agreement');
            }
            if ($agreement->isGenerated() || $agreement->document_path === null) {
                throw new LedgerException(__('Upload the signed PDF first.'), 'document');
            }
            if ($signedOn->isAfter(today())) {
                throw new LedgerException(__('The signing date cannot be in the future.'), 'signed_on');
            }
            $signers = $agreement->signers()->get();
            if ($signers->isEmpty()) {
                throw new LedgerException(__('Add at least one signer.'), 'signers');
            }
            if ($askPerson && $agreement->isWithCounterparty()) {
                // Nobody on the other side has a login or a person record to confirm with.
                throw new LedgerException(__('A counterparty agreement cannot ask for a confirmation. Record it as signed.'), 'ask_person');
            }
            if ($askPerson && ! $signers->contains('role', 'employee')) {
                throw new LedgerException(__('Add the person as a signer to ask them to confirm.'), 'signers');
            }

            $agreement->forceFill([
                'signed_on' => $signedOn,
                'recorded_by' => $user->id,
                'sent_at' => now(),
                // In force from the signing date unless the contract says otherwise.
                'effective_date' => $agreement->effective_date ?? $signedOn,
            ])->save();
            $this->event($agreement, null, 'recorded', null, ['by' => $user->id, 'signed_on' => $signedOn->toDateString()]);

            foreach ($signers as $signer) {
                if ($askPerson && $signer->role === 'employee') {
                    continue;
                }
                $signer->forceFill([
                    'status' => 'signed',
                    'signed_at' => $signedOn->startOfDay(),
                    'signature_type' => 'outside',
                    'typed_name' => $signer->name,
                ])->save();
                $this->event($agreement, $signer, 'signed_outside', null, ['by' => $user->id, 'signed_on' => $signedOn->toDateString()]);
            }

            activity('people')->causedBy($user)->performedOn($agreement)->event('agreement_recorded')
                ->withProperties(['signed_on' => $signedOn->toDateString(), 'confirmation' => $askPerson])->log('agreement_recorded');

            if (! $askPerson) {
                // Nobody is asked anything: no mails about it either.
                return $this->complete($agreement, notify: false, actor: $user);
            }

            $agreement->forceFill(['status' => AgreementStatus::Sent])->save();
            foreach ($signers->where('role', 'employee') as $signer) {
                $this->invite($agreement, $signer);
            }

            return $agreement;
        });
    }

    /** Find the signer behind a link token. */
    public function signerForToken(string $token): ?AgreementSigner
    {
        $hash = hash('sha256', $token);

        return AgreementSigner::query()->with('agreement.entity')
            ->where(fn ($q) => $q->where('token_hash', $hash)->orWhere('portal_token_hash', $hash))->first();
    }

    public function viewed(AgreementSigner $signer, Request $request): void
    {
        $first = $signer->viewed_at === null;
        if ($first) {
            $signer->forceFill(['viewed_at' => now()])->save();
        }
        $this->event($signer->agreement, $signer, 'viewed', $request);
        if ($first) {
            Audit::log('agreement_viewed', $signer->agreement, array_filter([
                'signer' => $signer->name, 'person_ids' => $signer->person_id ? [$signer->person_id] : null, 'ip' => $request->ip(),
            ]), $signer->user_id ? User::query()->find($signer->user_id) : null, anonymous: true);
        }
    }

    public function sendCode(AgreementSigner $signer, Request $request): void
    {
        $this->assertCanAct($signer);

        $code = (string) random_int(100000, 999999);
        $signer->forceFill([
            'otp_hash' => Hash::make($code),
            'otp_expires_at' => now()->addMinutes(self::OTP_TTL_MINUTES),
            'otp_attempts' => 0,
        ])->save();

        Notification::route('mail', [$signer->email => $signer->name])->notify(new SignatureCode($code, $signer->agreement->title));
        $this->event($signer->agreement, $signer, 'otp_sent', $request);
    }

    /**
     * @param  array{code?: string|null, type: string, image?: string|null, typed_name?: string|null}  $input  type drawn|typed, or confirm for a recorded agreement
     */
    public function sign(AgreementSigner $signer, array $input, Request $request, ?User $sessionUser = null): Agreement
    {
        // Signed in as this signer (portal, SSO): the session proves who
        // they are, as the emailed code does for a link.
        $bySession = $sessionUser !== null && self::isSigner($sessionUser, $signer);
        $sessionUserId = $bySession ? $sessionUser->id : null;

        // Failures (wrong code, tampered file) must persist their attempt
        // counter and audit event, so they are returned from the transaction
        // and thrown only after it commits.
        $result = DB::transaction(function () use ($signer, $input, $request, $bySession, $sessionUserId): Agreement|LedgerException {
            // Agreement first, then signer: concurrent signers (parallel mode)
            // serialise here, so the last one always sees everyone signed.
            $agreement = $this->lockAgreement($signer->agreement_id);
            /** @var AgreementSigner $signer */
            $signer = AgreementSigner::query()->whereKey($signer->id)->lockForUpdate()->firstOrFail();
            $signer->setRelation('agreement', $agreement);
            $this->assertCanAct($signer);

            if (! $bySession && ($signer->otp_hash === null || $signer->otp_expires_at === null || $signer->otp_expires_at->isPast())) {
                return new LedgerException(__('The code has expired. Request a new one.'), 'code');
            }
            if (! $bySession && $signer->otp_attempts >= self::OTP_MAX_ATTEMPTS) {
                return new LedgerException(__('Too many wrong codes. Request a new one.'), 'code');
            }
            if (! $bySession && ! Hash::check((string) ($input['code'] ?? ''), (string) $signer->otp_hash)) {
                $signer->increment('otp_attempts');
                $this->event($agreement, $signer, 'otp_failed', $request);

                return new LedgerException(__('That code is not right.'), 'code');
            }

            // A recorded agreement is confirmed, not signed again (and the other way round).
            if (($input['type'] === 'confirm') !== $agreement->isRecorded()) {
                return new LedgerException(__('This signing link is no longer active.'), 'agreement');
            }

            // The file must still be exactly what was sent.
            $hash = $this->documents->currentHash($agreement);
            if ($hash === null || ! hash_equals((string) $agreement->document_sha256, $hash)) {
                $this->event($agreement, $signer, 'tamper_detected', $request, ['found' => $hash]);

                return new LedgerException(__('The document has changed since it was sent. Signing is blocked; contact the sender.'), 'document');
            }

            $signer->forceFill([
                'status' => 'signed',
                'signed_at' => now(),
                'signature_type' => $input['type'],
                'signature_image' => $input['type'] === 'drawn' ? ($input['image'] ?? null) : null,
                'typed_name' => $input['type'] === 'typed' ? ($input['typed_name'] ?? $signer->name) : $signer->name,
                'ip' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
                'otp_hash' => null,
                'otp_expires_at' => null,
                'token_hash' => null, // the link is spent
                'portal_token_hash' => null,
            ])->save();
            $this->event($agreement, $signer, $input['type'] === 'confirm' ? 'confirmed' : 'signed', $request, ['type' => $input['type'], 'auth' => $bySession ? 'session' : 'email_code', 'user_id' => $sessionUserId]);

            $remaining = $agreement->signers()->where('status', '!=', 'signed')->get();

            if ($remaining->isEmpty()) {
                return $this->complete($agreement);
            }

            $agreement->forceFill(['status' => AgreementStatus::PartiallySigned])->save();
            if ($agreement->sequential) {
                $next = $remaining->first();
                if ($next->status === 'waiting') {
                    $this->invite($agreement, $next);
                }
            }

            return $agreement;
        });

        if ($result instanceof LedgerException) {
            throw $result;
        }

        return $result;
    }

    public function decline(AgreementSigner $signer, string $reason, Request $request): void
    {
        DB::transaction(function () use ($signer, $reason, $request) {
            $agreement = $this->lockAgreement($signer->agreement_id);
            /** @var AgreementSigner $signer */
            $signer = AgreementSigner::query()->whereKey($signer->id)->lockForUpdate()->firstOrFail();
            $signer->setRelation('agreement', $agreement);
            $this->assertCanAct($signer);

            $signer->forceFill(['status' => 'declined', 'declined_reason' => $reason, 'token_hash' => null, 'portal_token_hash' => null])->save();
            $agreement->forceFill(['status' => AgreementStatus::Declined])->save();
            $this->event($agreement, $signer, 'declined', $request, ['reason' => $reason]);

            if ($creator = $agreement->creator) {
                DB::afterCommit(fn () => $creator->notify(new AgreementUpdated($agreement, 'declined', route('people.agreements.show', $agreement))));
            }
        });
    }

    public function void(Agreement $agreement, string $reason, User $user): void
    {
        DB::transaction(function () use ($agreement, $reason, $user) {
            $agreement = $this->lockAgreement($agreement->id);
            if ($agreement->status === AgreementStatus::Signed) {
                throw new LedgerException(__('A signed agreement cannot be voided. Record a termination or amendment instead.'), 'agreement');
            }
            if (! $agreement->status->isOpen() && $agreement->status !== AgreementStatus::Draft) {
                throw new LedgerException(__('Only drafts and open agreements can be voided.'), 'agreement');
            }

            $agreement->forceFill(['status' => AgreementStatus::Void, 'void_reason' => $reason])->save();
            $agreement->signers()->update(['token_hash' => null, 'portal_token_hash' => null, 'otp_hash' => null]);
            $this->event($agreement, null, 'voided', null, ['reason' => $reason, 'by' => $user->id]);
            activity('people')->causedBy($user)->performedOn($agreement)->event('agreement_voided')->withProperties(['reason' => $reason])->log('agreement_voided');
        });
    }

    /**
     * Send a pending signer a fresh link (the old one stops working).
     * False when nothing was sent (not their turn yet, already signed, closed).
     */
    public function remind(AgreementSigner $signer): bool
    {
        return DB::transaction(function () use ($signer): bool {
            $agreement = $this->lockAgreement($signer->agreement_id);
            $signer = $agreement->signers()->whereKey($signer->id)->lockForUpdate()->firstOrFail();
            if ($signer->status !== 'pending' || ! $agreement->status->isOpen()) {
                return false;
            }

            $this->invite($agreement, $signer, reminder: true);

            return true;
        });
    }

    /** @param  User|null  $actor  who recorded it; null when the last signer completed it */
    private function complete(Agreement $agreement, bool $notify = true, ?User $actor = null): Agreement
    {
        $agreement->forceFill(['status' => AgreementStatus::Signed, 'completed_at' => now()])->save();
        $this->event($agreement, null, 'completed', null);
        $this->documents->generateSigned($agreement->fresh());
        // Once the signature is committed (no locks held while qpdf runs):
        // stamp signature boxes into the upload, then file the result with
        // the counterparty's papers. The agreement is signed either way.
        $id = $agreement->id;
        DB::afterCommit(function () use ($id, $actor) {
            $signed = Agreement::query()->find($id);
            if ($signed === null) {
                return;
            }
            try {
                $this->documents->stampSigned($signed);
            } catch (\Throwable $e) {
                report($e);
            }
            if ($signed->isWithCounterparty()) {
                try {
                    $this->counterpartyDocuments->fileAgreement($signed->fresh() ?? $signed, $actor);
                } catch (\Throwable $e) {
                    // The copy can be filed by hand (counterparties:file-agreements).
                    report($e);
                }
            }
        });
        if (! $notify) {
            return $agreement->fresh();
        }

        $url = route('people.agreements.show', $agreement);
        // Signers recorded from a paper copy took no part here: no mail for them.
        $signers = $agreement->signers()->get()->where('signature_type', '!=', 'outside');
        $creator = $agreement->creator;
        DB::afterCommit(function () use ($agreement, $signers, $creator, $url) {
            foreach ($signers as $signer) {
                Notification::route('mail', [$signer->email => $signer->name])->notify(new AgreementUpdated($agreement, 'completed'));
            }
            $creator?->notify(new AgreementUpdated($agreement, 'completed', $url));
        });

        return $agreement->fresh();
    }

    private function invite(Agreement $agreement, AgreementSigner $signer, bool $reminder = false): void
    {
        $token = Str::random(48);
        $signer->forceFill(['status' => 'pending', 'token_hash' => hash('sha256', $token), 'reminded_at' => $reminder ? now() : $signer->reminded_at])->save();

        // Only once the token is committed: a rolled-back invite must not mail a dead link.
        $url = route('sign.show', $token);
        DB::afterCommit(fn () => Notification::route('mail', [$signer->email => $signer->name])
            ->notify(new SignatureRequested($agreement, $url, $reminder)));
        $this->event($agreement, $signer, $reminder ? 'reminded' : 'invited', null);
    }

    /** The signed-in user is this signer (their login or their person record). */
    public static function isSigner(User $user, AgreementSigner $signer): bool
    {
        if ($signer->user_id !== null) {
            return $signer->user_id === $user->id;
        }

        return $signer->person_id !== null && $signer->person_id === $user->person?->id;
    }

    /**
     * A signing link for a signed-in signer whose turn it is (the emailed
     * link stays valid; signing spends both).
     */
    public function portalLink(AgreementSigner $signer, User $user): ?string
    {
        if (! self::isSigner($user, $signer) || $signer->status !== 'pending' || $signer->token_hash === null || ! $signer->agreement->status->isOpen()) {
            return null;
        }
        $token = Str::random(48);
        $signer->forceFill(['portal_token_hash' => hash('sha256', $token)])->save();

        return $token;
    }

    private function lockAgreement(int $id): Agreement
    {
        /** @var Agreement $agreement */
        $agreement = Agreement::query()->whereKey($id)->lockForUpdate()->firstOrFail();

        return $agreement;
    }

    private function assertCanAct(AgreementSigner $signer): void
    {
        if ($signer->status !== 'pending' || ! $signer->agreement->status->isOpen()) {
            throw new LedgerException(__('This signing link is no longer active.'), 'agreement');
        }
    }

    /** @param array<string, mixed> $meta */
    private function event(Agreement $agreement, ?AgreementSigner $signer, string $event, ?Request $request, array $meta = []): void
    {
        SignatureEvent::query()->create([
            'agreement_id' => $agreement->id,
            'agreement_signer_id' => $signer?->id,
            'event' => $event,
            'ip' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 1000) : null,
            'document_sha256' => $agreement->document_sha256,
            'meta' => $meta ?: null,
        ]);

        // The signature trail stays in signature_events; the activity log
        // gets the milestones, attributed to the signer.
        if (in_array($event, ['signed', 'confirmed', 'declined', 'completed', 'reminded', 'tamper_detected'], true)) {
            Audit::log('agreement_'.$event, $agreement, array_filter([
                'signer' => $signer?->name,
                'person_ids' => $signer?->person_id ? [$signer->person_id] : null,
                'ip' => $request?->ip(),
                'reason' => $meta['reason'] ?? null,
            ]), $signer?->user_id ? User::query()->find($signer->user_id) : null, anonymous: $request !== null);
        }
    }
}
