<div class="certificate">
    <h1>Signature certificate</h1>
    <p>
        {{ $agreement->title }}<br>
        Agreement #{{ $agreement->id }} · {{ $agreement->entity->legal_name ?? $agreement->entity->name }}
    </p>
    @if ($agreement->signed_on)
        <p class="muted">
            Signed outside Onse on {{ $agreement->signed_on->toDateString() }}. The signed document was uploaded
            and recorded by {{ $agreement->recorder?->name ?? 'a user' }} on {{ $agreement->sent_at?->toDateString() }};
            it is identified by the fingerprint below. Signers marked "confirmed" opened it through a personal link,
            entered a one-time code sent to their email address and confirmed it is the agreement they signed.
        </p>
    @else
        <p class="muted">
            Simple electronic signatures (eIDAS Art. 3(10)). Each signer opened the document through a personal link,
            confirmed a one-time code sent to their email address and consented to sign electronically.
        </p>
    @endif
    <p>Document fingerprint (SHA-256):<br><span class="hash">{{ $agreement->document_sha256 }}</span></p>

    <table>
        <tr><th>Signer</th><th>Email</th><th>Signed</th><th>IP</th></tr>
        @foreach ($signers as $signer)
            <tr>
                <td>{{ $signer->name }} ({{ $signer->role }})</td>
                <td>{{ $signer->email }}</td>
                <td>
                    @if ($signer->signature_type === 'outside')
                        @if ($agreement->signed_on === null)
                            Before {{ $signer->signed_at?->toDateString() }} (outside Onse, recorded when sent)
                        @else
                            {{ $signer->signed_at?->toDateString() }} (outside Onse)
                        @endif
                    @else
                        {{ $signer->signed_at?->toIso8601String() }}{{ $signer->signature_type === 'confirm' ? ' (confirmed)' : '' }}
                    @endif
                </td>
                <td>{{ $signer->ip }}</td>
            </tr>
        @endforeach
    </table>

    <h1 style="margin-top: 18px; font-size: 14px;">Audit trail</h1>
    <table>
        <tr><th>When (UTC)</th><th>Event</th><th>Signer</th><th>IP</th><th>Document hash</th></tr>
        @foreach ($agreement->events as $event)
            <tr>
                <td>{{ $event->created_at->utc()->format('Y-m-d H:i:s') }}</td>
                <td>{{ $event->event }}</td>
                <td>{{ $event->signer?->name }}</td>
                <td>{{ $event->ip }}</td>
                <td class="hash">{{ $event->document_sha256 }}</td>
            </tr>
        @endforeach
    </table>
</div>
