<?php

namespace App\Http\Controllers\People;

use App\Http\Controllers\Controller;
use App\Ledger\LedgerException;
use App\Models\AgreementSigner;
use App\Models\User;
use App\People\AgreementDocuments;
use App\People\Signing;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The signer's side: reached through the personal link, no account needed.
 * The link token, the one-time code and the signer's own email are the
 * authentication (simple electronic signature).
 */
class SigningController extends Controller
{
    public function show(Request $request, string $token, Signing $signing): Response
    {
        $signer = $this->signer($token, $signing);
        $active = $signer->status === 'pending' && $signer->agreement->status->isOpen();

        if ($active) {
            $signing->viewed($signer, $request);
        }

        $agreement = $signer->agreement;

        return Inertia::render('sign/show', [
            'token' => $token,
            'active' => $active,
            'signer' => ['name' => $signer->name, 'email' => $this->maskEmail($signer->email), 'status' => $signer->status, 'role' => $signer->role],
            'agreement' => [
                'title' => $agreement->title,
                'entity' => $agreement->entity->legal_name ?? $agreement->entity->name,
                'status' => $agreement->status->value,
                'documentSha256' => $agreement->document_sha256,
                'signedOn' => $agreement->signed_on?->toDateString(),
            ],
            // Where this signer's signature, name and date will be stamped (a recorded agreement is never stamped).
            'boxes' => $agreement->isRecorded() ? [] : array_values(array_filter($agreement->placements ?? [], fn (array $p) => $p['signer'] === $signer->position)),
            'codeSent' => $signer->otp_expires_at?->isFuture() ?? false,
            // Signed in as this signer: no emailed code needed.
            'signedIn' => $request->user() instanceof User && Signing::isSigner($request->user(), $signer),
            'status' => $request->session()->get('status'),
        ]);
    }

    public function document(string $token, Signing $signing, AgreementDocuments $documents): StreamedResponse
    {
        $signer = $this->signer($token, $signing);
        $agreement = $signer->agreement;
        abort_if($agreement->document_path === null, 404);

        return $documents->disk($agreement)->response($agreement->document_path, 'document.pdf', [
            'Content-Type' => 'application/pdf',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store',
            // Shown inside the signing page; the proxy's default
            // X-Frame-Options DENY would leave a blank frame.
            'X-Frame-Options' => 'SAMEORIGIN',
            'Content-Security-Policy' => "frame-ancestors 'self'",
        ]);
    }

    public function code(Request $request, string $token, Signing $signing): RedirectResponse
    {
        $signer = $this->signer($token, $signing);

        try {
            $signing->sendCode($signer, $request);
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        return back()->with('status', __('We sent a code to :email.', ['email' => $this->maskEmail($signer->email)]));
    }

    public function sign(Request $request, string $token, Signing $signing): RedirectResponse
    {
        $signer = $this->signer($token, $signing);

        $sessionUser = $request->user() instanceof User && Signing::isSigner($request->user(), $signer) ? $request->user() : null;
        $data = $request->validate([
            'code' => [$sessionUser ? 'nullable' : 'required', 'digits:6'],
            // A recorded agreement is confirmed; anything else is signed.
            'type' => ['required', Rule::in($signer->agreement->isRecorded() ? ['confirm'] : ['drawn', 'typed'])],
            // A small PNG data URL from the signature pad.
            'image' => ['nullable', 'required_if:type,drawn', 'string', 'max:300000', 'regex:/^data:image\/png;base64,[A-Za-z0-9+\/=]+$/'],
            'typed_name' => ['nullable', 'required_if:type,typed', 'string', 'max:255'],
            'consent' => ['accepted'],
        ]);

        try {
            $signing->sign($signer, $data, $request, $sessionUser);
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        return $this->done($signer->fresh() ?? $signer, $signer->agreement->isRecorded()
            ? __('Thank you — your confirmation is recorded.')
            : __('Thank you — your signature is recorded.'));
    }

    public function decline(Request $request, string $token, Signing $signing): RedirectResponse
    {
        $signer = $this->signer($token, $signing);
        $reason = $request->validate(['reason' => ['required', 'string', 'max:1000']])['reason'];

        try {
            $signing->decline($signer, $reason, $request);
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        return $this->done($signer->fresh() ?? $signer, $signer->agreement->isRecorded()
            ? __('You said this is not the agreement you signed. The sender has been told.')
            : __('You declined to sign. The sender has been told.'));
    }

    /**
     * After signing or declining the link is spent: show the outcome on a
     * page that does not need the token.
     */
    public function finished(Request $request): Response|RedirectResponse
    {
        $done = $request->session()->get('signing_done');
        if (! is_array($done)) {
            return redirect('/');
        }

        return Inertia::render('sign/show', [...$done, 'token' => '', 'active' => false, 'codeSent' => false]);
    }

    private function done(AgreementSigner $signer, string $message): RedirectResponse
    {
        $agreement = $signer->agreement;

        return to_route('sign.finished')->with('signing_done', [
            'signer' => ['name' => $signer->name, 'email' => $this->maskEmail($signer->email), 'status' => $signer->status, 'role' => $signer->role],
            'agreement' => ['title' => $agreement->title, 'entity' => $agreement->entity->legal_name ?? $agreement->entity->name, 'status' => $agreement->status->value, 'documentSha256' => $agreement->document_sha256, 'signedOn' => $agreement->signed_on?->toDateString()],
            'status' => $message,
        ]);
    }

    private function signer(string $token, Signing $signing): AgreementSigner
    {
        $signer = strlen($token) === 48 ? $signing->signerForToken($token) : null;
        abort_if($signer === null, 404);

        return $signer;
    }

    private function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 2).str_repeat('•', max(1, mb_strlen($local) - 2)).'@'.$domain;
    }
}
