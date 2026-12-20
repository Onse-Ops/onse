<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Signature certificate — {{ $agreement->title }}</title>
    <style>
        @page { margin: 22mm 18mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 11px; line-height: 1.5; color: #111; }
        h1 { font-size: 18px; margin: 0 0 12px; }
        .muted { color: #666; font-size: 9px; }
        table { width: 100%; border-collapse: collapse; }
        td, th { text-align: left; padding: 4px 6px; border-bottom: 1px solid #ddd; vertical-align: top; font-size: 9px; }
        .hash { font-family: "DejaVu Sans Mono", monospace; font-size: 8px; word-break: break-all; }
        .sig img { max-height: 50px; max-width: 200px; }
        .typed { font-family: "DejaVu Serif", serif; font-style: italic; font-size: 18px; }
    </style>
</head>
<body>
    @if ($stamped ?? false)
        <p class="muted">The pages before this certificate are the uploaded document with the signatures placed in the boxes the sender marked. The uploaded document itself, with the SHA-256 fingerprint below, is kept unaltered.</p>
    @else
        <p class="muted">This certificate belongs to the uploaded document with the SHA-256 fingerprint below. The document itself is kept unaltered.</p>
    @endif
    <table>
        @foreach ($signers as $signer)
            <tr class="sig">
                <td>{{ $signer->name }}</td>
                <td>
                    @if ($signer->signature_type === 'drawn' && $signer->signature_image)
                        <img src="{{ $signer->signature_image }}" alt="">
                    @elseif ($signer->signature_type === 'outside' && $agreement->signed_on === null)
                        Had signed the uploaded document outside Onse before it was sent on {{ $signer->signed_at?->toDateString() }}
                    @elseif ($signer->signature_type === 'outside')
                        Signed outside Onse on {{ $agreement->signed_on->toDateString() }} (see the uploaded document)
                    @elseif ($signer->signature_type === 'confirm')
                        Confirmed electronically that they signed this document on {{ $agreement->signed_on?->toDateString() }}
                    @else
                        <span class="typed">{{ $signer->typed_name }}</span>
                    @endif
                </td>
            </tr>
        @endforeach
    </table>
    @include('agreements.partials.trail')
</body>
</html>
