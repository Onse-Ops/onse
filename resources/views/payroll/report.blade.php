@php
    use App\Ledger\Money;
    use App\People\AgreementRenderer;
    $fmt = fn ($v, string $c) => AgreementRenderer::formatAmount(Money::of((string) $v), $c);
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Payroll') }} {{ $run->label() }} · {{ $run->entity->code }}</title>
    <style>
        @page { margin: 14mm 12mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 9px; line-height: 1.4; color: #111; }
        h1 { font-size: 16px; margin: 0 0 2px; }
        h2 { font-size: 11px; margin: 14px 0 4px; text-transform: uppercase; letter-spacing: .04em; }
        .muted { color: #666; }
        .draft { display: inline-block; padding: 1px 6px; border: 1px solid #b45309; color: #b45309; font-weight: bold; }
        table { width: 100%; border-collapse: collapse; }
        td, th { text-align: left; padding: 3px 5px; border-bottom: 1px solid #ddd; vertical-align: top; }
        th { font-size: 8px; color: #555; text-transform: uppercase; border-bottom: 1px solid #999; }
        .num { text-align: right; white-space: nowrap; }
        .total td { font-weight: bold; border-top: 1px solid #111; border-bottom: none; }
        .big { font-size: 15px; font-weight: bold; }
        .head td { border: none; padding: 0; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td>
                <h1>{{ __('Payroll') }} — {{ $run->period->translatedFormat('F Y') }}</h1>
                <div>{{ $run->entity->legal_name ?? $run->entity->name }} ({{ $run->entity->code }})</div>
            </td>
            <td class="num">
                @if ($run->status->value === 'draft' || $run->status->value === 'submitted')
                    <span class="draft">{{ $run->status->label() }} — {{ __('not approved') }}</span>
                @else
                    <strong>{{ $run->status->label() }}</strong>
                @endif
                <div class="muted">
                    @if ($run->approved_at)
                        {{ __('Approved by :name on :date', ['name' => $run->approver?->name ?? '—', 'date' => $run->approved_at->toDateString()]) }}<br>
                    @endif
                    {{ __('Generated :date', ['date' => now()->toDateString()]) }}
                </div>
            </td>
        </tr>
    </table>

    @if ($combined)
        <h2>{{ __('Summary') }}</h2>
        <div class="big">≈ {{ $fmt($combined['net'], $combined['currency']) }} {{ $combined['currency'] }} <span class="muted" style="font-size:9px;font-weight:normal">{{ __('net pay in total, at the rates of :date', ['date' => $combined['date']]) }}@if ($combined['missing'] !== []) · {{ __('without :currencies (no rate)', ['currencies' => implode(', ', $combined['missing'])]) }}@endif</span></div>
    @endif

    <table style="margin-top:6px">
        <tr>
            <th>{{ __('Currency') }}</th>
            <th class="num">{{ __('Gross') }}</th>
            <th class="num">{{ __('Deductions') }}</th>
            <th class="num">{{ __('Net pay') }}</th>
            <th class="num">{{ __('Employer taxes') }}</th>
            <th class="num">{{ __('Paid') }}</th>
            <th class="num">{{ __('Outstanding') }}</th>
        </tr>
        @foreach ($totals as $t)
            <tr>
                <td>{{ $t['currency'] }}</td>
                <td class="num">{{ $fmt($t['gross'], $t['currency']) }}</td>
                <td class="num">{{ $fmt($t['deduction'], $t['currency']) }}</td>
                <td class="num"><strong>{{ $fmt($t['net'], $t['currency']) }}</strong></td>
                <td class="num">{{ $fmt($t['tax'], $t['currency']) }}</td>
                <td class="num">{{ $fmt($t['paid'], $t['currency']) }}</td>
                <td class="num">{{ $fmt($t['outstanding'], $t['currency']) }}</td>
            </tr>
        @endforeach
    </table>

    <h2>{{ __('People') }} ({{ $people }})</h2>
    <table>
        <tr>
            <th>{{ __('Person') }}</th>
            <th>{{ __('Role') }}</th>
            <th>{{ __('Currency') }}</th>
            <th class="num">{{ __('Base pay') }}</th>
            <th class="num">{{ __('Bonus and allowance') }}</th>
            <th class="num">{{ __('Deductions') }}</th>
            <th class="num">{{ __('Net pay') }}</th>
            <th class="num">{{ __('Paid') }}</th>
            <th class="num">{{ __('Outstanding') }}</th>
            @if ($combined)<th class="num">≈ {{ $combined['currency'] }}</th>@endif
        </tr>
        @foreach ($rows as $r)
            <tr>
                <td>{{ $r['person'] }}</td>
                <td>{{ $r['role'] }}</td>
                <td>{{ $r['currency'] }}</td>
                <td class="num">{{ $fmt($r['base'], $r['currency']) }}</td>
                <td class="num">{{ $r['extras'] === '0' ? '—' : $fmt($r['extras'], $r['currency']) }}</td>
                <td class="num">{{ $r['deduction'] === '0' ? '—' : $fmt($r['deduction'], $r['currency']) }}</td>
                <td class="num"><strong>{{ $fmt($r['net'], $r['currency']) }}</strong></td>
                <td class="num">{{ $fmt($r['paid'], $r['currency']) }}</td>
                <td class="num">{{ $r['outstanding'] === '0' ? '—' : $fmt($r['outstanding'], $r['currency']) }}</td>
                @if ($combined)<td class="num muted">{{ $r['approx'] === null ? '—' : $fmt($r['approx'], $combined['currency']) }}</td>@endif
            </tr>
        @endforeach
        @if ($combined)
            <tr class="total">
                <td colspan="9">{{ __('Total') }}</td>
                <td class="num">{{ $fmt($combined['net'], $combined['currency']) }}</td>
            </tr>
        @endif
    </table>

    @if ($payments->isNotEmpty())
        <h2>{{ __('Payments') }}</h2>
        <table>
            <tr>
                <th>{{ __('Date') }}</th>
                <th>{{ __('Paid from') }}</th>
                <th>{{ __('People') }}</th>
                <th class="num">{{ __('Amount') }}</th>
            </tr>
            @foreach ($payments as $p)
                <tr>
                    <td>{{ $p->date->toDateString() }}</td>
                    <td>{{ $p->moneyAccount->name }}</td>
                    <td>{{ $p->items->map(fn ($i) => $i->line->person->displayName())->unique()->implode(', ') }}</td>
                    <td class="num">{{ $fmt($p->items->reduce(fn ($c, $i) => $c->plus((string) $i->paid), Money::of('0')), $p->moneyAccount->currency_code) }} {{ $p->moneyAccount->currency_code }}</td>
                </tr>
            @endforeach
        </table>
    @endif
</body>
</html>
