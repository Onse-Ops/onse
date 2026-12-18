<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $agreement->title }}</title>
    <style>
        @page { margin: 22mm 18mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 11px; line-height: 1.5; color: #111; }
        h1 { font-size: 18px; margin: 0 0 12px; }
        .doc h1, .doc h2, .doc h3 { margin-top: 16px; }
        .signatures { margin-top: 32px; page-break-inside: avoid; }
        .signature { display: inline-block; width: 45%; margin-right: 4%; vertical-align: top; }
        .signature img { max-height: 60px; max-width: 220px; }
        .typed { font-family: "DejaVu Serif", serif; font-style: italic; font-size: 20px; }
        .muted { color: #666; font-size: 9px; }
        .certificate { page-break-before: always; }
        table { width: 100%; border-collapse: collapse; }
        td, th { text-align: left; padding: 4px 6px; border-bottom: 1px solid #ddd; vertical-align: top; font-size: 9px; }
        .hash { font-family: "DejaVu Sans Mono", monospace; font-size: 8px; word-break: break-all; }
    </style>
</head>
<body>
    <div class="doc">{!! $agreement->body_html !!}</div>

    @if ($certificate)
        <div class="signatures">
            @foreach ($signers as $signer)
                <div class="signature">
                    <div class="muted">{{ match ($signer->role) { 'company' => $agreement->entity->legal_name ?? $agreement->entity->name, 'counterparty' => $agreement->counterparty?->name ?? 'Signed', default => 'Signed' } }}</div>
                    @if ($signer->signature_type === 'drawn' && $signer->signature_image)
                        <img src="{{ $signer->signature_image }}" alt="">
                    @else
                        <div class="typed">{{ $signer->typed_name }}</div>
                    @endif
                    <div>{{ $signer->name }}</div>
                    <div class="muted">{{ $signer->signed_at?->toIso8601String() }}</div>
                </div>
            @endforeach
        </div>
        @include('agreements.partials.trail')
    @endif
</body>
</html>
