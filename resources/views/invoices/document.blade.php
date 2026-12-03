@php
    // Invoices go out in English, like the books. Country names in English too.
    $country = fn (?string $code) => $code ? (\Locale::getDisplayRegion('-'.$code, 'en') ?: $code) : null;
    $party = function (array $p) use ($country) {
        $rows = array_filter([
            $p['address'] ?? null,
            $country($p['country'] ?? null),
            ! empty($p['registration_number']) ? 'Reg. No. '.$p['registration_number'] : null,
            ! empty($p['tax_id']) ? 'Tax ID '.$p['tax_id'] : null,
            ! empty($p['vat_id']) ? 'VAT ID '.$p['vat_id'] : null,
            $p['email'] ?? null,
        ]);

        return $rows;
    };
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $doc['title'] }} {{ $doc['number'] }}</title>
    <style>
        @page { margin: 18mm 16mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 10px; line-height: 1.45; color: #111; }
        h1 { font-size: 20px; margin: 0; }
        .muted { color: #666; }
        .small { font-size: 8.5px; }
        .head td { vertical-align: top; border: 0; padding: 0; }
        table { width: 100%; border-collapse: collapse; }
        .lines { margin-top: 18px; }
        .lines th { text-align: left; font-weight: bold; border-bottom: 1.5px solid #111; padding: 5px 4px; }
        .lines td { border-bottom: 1px solid #e3e3e3; padding: 5px 4px; vertical-align: top; }
        .num { text-align: right; white-space: nowrap; }
        .totals { width: 45%; margin-left: 55%; margin-top: 8px; }
        .totals td { padding: 3px 4px; }
        .totals .grand td { font-weight: bold; font-size: 12px; border-top: 1.5px solid #111; padding-top: 6px; }
        .box { margin-top: 18px; }
        .box h3 { font-size: 10px; margin: 0 0 4px; text-transform: uppercase; letter-spacing: .04em; color: #444; }
        .mono { font-family: "DejaVu Sans Mono", monospace; font-size: 9px; }
        .draft { color: #b45309; font-weight: bold; }
        .footer { margin-top: 26px; border-top: 1px solid #e3e3e3; padding-top: 6px; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td style="width: 55%">
                @if (! empty($doc['logo']))
                    <img src="{{ $doc['logo'] }}" alt="" style="max-height: 42px; max-width: 160px; margin-bottom: 8px;">
                @endif
                <strong>{{ $doc['seller']['name'] ?? '' }}</strong>
                @foreach ($party($doc['seller']) as $row)
                    <div class="muted">{{ $row }}</div>
                @endforeach
            </td>
            <td style="width: 45%; text-align: right;">
                <h1>{{ $doc['title'] }}</h1>
                @if ($doc['draft'])
                    <div class="draft">DRAFT — not issued</div>
                @else
                    <div><strong>{{ $doc['number'] }}</strong></div>
                @endif
                <div>Date: {{ $doc['issueDate'] }}</div>
                @if ($doc['supplyDate'])<div>Date of supply: {{ $doc['supplyDate'] }}</div>@endif
                @if ($doc['dueDate'])<div>Due: {{ $doc['dueDate'] }}</div>@endif
                @if ($doc['creditOf'])<div>Cancels invoice {{ $doc['creditOf'] }}</div>
                @elseif ($doc['reference'])<div>Reference: {{ $doc['reference'] }}</div>@endif
            </td>
        </tr>
    </table>

    <div class="box">
        <h3>{{ $doc['title'] === 'Bill' ? 'Billed to' : 'Bill to' }}</h3>
        <strong>{{ $doc['buyer']['name'] ?? '' }}</strong>
        @foreach ($party($doc['buyer']) as $row)
            <div class="muted">{{ $row }}</div>
        @endforeach
    </div>

    <table class="lines">
        <thead>
            <tr>
                <th>Description</th>
                <th class="num">Qty</th>
                <th class="num">Unit price</th>
                <th>Tax</th>
                <th class="num">Amount ({{ $doc['currency'] }})</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($doc['lines'] as $line)
                <tr>
                    <td>{!! nl2br(e($line['description'])) !!}</td>
                    <td class="num">{{ $line['quantity'] }}</td>
                    <td class="num">{{ $line['unitPrice'] }}</td>
                    <td>{{ $line['tax'] ?? '—' }}</td>
                    <td class="num">{{ $line['net'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table class="totals">
        <tr><td>Subtotal</td><td class="num">{{ $doc['subtotal'] }}</td></tr>
        @foreach ($doc['taxes'] as $tax)
            <tr><td>{{ $tax['name'] }}</td><td class="num">{{ $tax['amount'] }}</td></tr>
        @endforeach
        <tr class="grand"><td>Total {{ $doc['currency'] }}</td><td class="num">{{ $doc['total'] }}</td></tr>
        @if ($doc['paid'])
            <tr><td>Paid</td><td class="num">{{ $doc['paid'] }}</td></tr>
            <tr><td><strong>Amount due</strong></td><td class="num"><strong>{{ $doc['due'] }}</strong></td></tr>
        @endif
    </table>

    @foreach ($doc['taxNotes'] as $note)
        <p class="small">{{ $note }}</p>
    @endforeach

    @if ($doc['notes'])
        <div class="box">
            <h3>Notes</h3>
            <div>{!! nl2br(e($doc['notes'])) !!}</div>
        </div>
    @endif

    @if (! empty($doc['accounts']) || ! empty($doc['wallets']))
        <div class="box">
            <h3>How to pay</h3>
            @foreach ($doc['accounts'] as $a)
                <div>
                    <strong>{{ $a['currency'] }}</strong> — {{ $a['institution'] ?: $a['name'] }}
                    @if ($a['identifier'])<span class="mono">{{ $a['identifier'] }}</span>@endif
                </div>
            @endforeach
            @foreach ($doc['wallets'] as $w)
                <div>
                    <strong>{{ $w['network'] }}</strong>@if (! empty($w['tokens'])) ({{ implode(', ', $w['tokens']) }})@endif:
                    <span class="mono">{{ $w['address'] }}</span>
                </div>
            @endforeach
            @if ($doc['number'] && ! $doc['draft'])
                <div class="muted small">Please quote {{ $doc['number'] }} with your payment.</div>
            @endif
        </div>
    @endif

    @if ($doc['footer'])
        <div class="footer muted small">{!! nl2br(e($doc['footer'])) !!}</div>
    @endif
</body>
</html>
