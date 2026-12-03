@php
    use App\Ledger\Money;
    use App\People\AgreementRenderer;
    use Brick\Math\RoundingMode;
    // Report figures: two decimals, thin-space thousands, a real minus sign.
    $n = function ($v): string {
        if ($v === null) {
            return '—';
        }
        $d = Money::of((string) $v)->toScale(2, RoundingMode::HalfUp);
        [$int, $frac] = explode('.', (string) $d->abs());

        return ($d->isNegative() ? '−' : '').strrev(implode(' ', str_split(strrev($int), 3))).'.'.$frac;
    };
    $amount = fn ($v, string $c) => AgreementRenderer::formatAmount(Money::of((string) $v), $c).' '.$c;
    $currency = $data['currency'];
    $in = $unbooked['movements']['in'];
    $paid = $unbooked['movements']['out'];
    $drafts = $unbooked['drafts'];
    $hasUnbooked = $in['count'] + $paid['count'] + $drafts['count'] > 0;
    $hasBudget = ! $matrix && collect($data['rows'])->contains(fn ($r) => $r['budget'] !== null);
    $missing = array_values(array_unique([...$data['missingRates'], ...$unbooked['missingRates'], ...($financing['missingRates'] ?? [])]));
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Profit and loss') }} {{ $from->toDateString() }} – {{ $to->toDateString() }}</title>
    <style>
        @page { margin: 14mm 12mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 9px; line-height: 1.4; color: #111; }
        h1 { font-size: 16px; margin: 0 0 2px; }
        h2 { font-size: 11px; margin: 16px 0 4px; text-transform: uppercase; letter-spacing: .04em; }
        h3 { font-size: 10px; margin: 0 0 2px; }
        .muted { color: #666; }
        table { width: 100%; border-collapse: collapse; }
        td, th { text-align: left; padding: 3px 5px; border-bottom: 1px solid #ddd; vertical-align: top; }
        th { font-size: 8px; color: #555; text-transform: uppercase; border-bottom: 1px solid #999; }
        .num { text-align: right; white-space: nowrap; }
        .indent { padding-left: 14px; }
        .subtotal td { font-weight: bold; background: #f3f4f6; border-top: 1px solid #999; }
        .total td { font-weight: bold; border-top: 1px solid #111; border-bottom: none; }
        .head td { border: none; padding: 0; }
        .cards td.card { width: 50%; border: 1px solid #ddd; padding: 8px; }
        .cards td.gap { width: 10px; border: none; }
        .card table td { border-bottom: none; padding: 2px 0; }
        .note { margin-top: 8px; font-size: 8px; color: #666; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td>
                <h1>{{ __('Profit and loss') }}</h1>
                <div>
                    @if ($consolidated)
                        {{ __('Consolidated') }}: {{ $entities->pluck('code')->implode(', ') }}
                    @else
                        {{ $entities->first()->legal_name ?? $entities->first()->name }} ({{ $entities->first()->code }})
                    @endif
                </div>
            </td>
            <td class="num">
                <strong>{{ __(':from – :to, in :currency', ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'currency' => $currency]) }}</strong>
                <div class="muted">{{ __('Generated :date', ['date' => now()->toDateString()]) }}</div>
            </td>
        </tr>
    </table>

    <table style="margin-top:10px">
        @if ($matrix)
            <tr>
                <th>{{ __('P&L line') }}</th>
                @foreach ($data['columns'] as $c)
                    <th class="num">{{ $c['label'] }}</th>
                @endforeach
            </tr>
            @foreach ($data['rows'] as $r)
                <tr class="{{ $r['kind'] === 'subtotal' ? 'subtotal' : '' }}">
                    <td class="{{ $r['kind'] === 'subtotal' ? '' : 'indent' }}">{{ $r['name'] }}</td>
                    @foreach ($r['values'] as $v)
                        <td class="num">{{ $n($v) }}</td>
                    @endforeach
                </tr>
            @endforeach
        @else
            <tr>
                <th>{{ __('Line') }}</th>
                <th class="num">{{ __('Actual') }}</th>
                @if ($hasBudget)
                    <th class="num">{{ __('Budget') }}</th>
                    <th class="num">{{ __('Variance') }}</th>
                    <th class="num">%</th>
                @endif
                <th class="num">{{ __('Prior year') }}</th>
            </tr>
            @foreach ($data['rows'] as $r)
                <tr class="{{ $r['kind'] === 'subtotal' ? 'subtotal' : '' }}">
                    <td class="{{ $r['kind'] === 'subtotal' ? '' : 'indent' }}">{{ $r['name'] }}</td>
                    <td class="num">{{ $n($r['actual']) }}</td>
                    @if ($hasBudget)
                        <td class="num muted">{{ $n($r['budget']) }}</td>
                        <td class="num">{{ $n($r['variance']) }}</td>
                        <td class="num">{{ $r['variancePct'] === null ? '—' : $r['variancePct'].'%' }}</td>
                    @endif
                    <td class="num muted">{{ $n($r['prior']) }}</td>
                </tr>
            @endforeach
        @endif
    </table>
    <div class="note">{{ __('Costs are shown as positive numbers; subtotals are the result. Consolidated figures leave out intercompany revenue and costs.') }}</div>

    @if (($financing['groups'] ?? []) !== [])
        <h2>{{ __('Financing (not in the P&L)') }}</h2>
        <div class="muted" style="margin-bottom:6px">{{ __('Money put in by owners, lenders and people paying from their own pocket. It funds the business but is not income, so the P&L above leaves it out. Negative: paid back or distributed.') }}</div>
        <table>
            <thead><tr><th></th><th class="num">{{ __('Actual') }}</th><th class="num">{{ __('Prior year') }}</th></tr></thead>
            <tbody>
                @foreach ($financing['groups'] as $g)
                    <tr class="subtotal"><td>{{ $financingLabels[$g['key']] }}</td><td class="num">{{ $n($g['actual']) }}</td><td class="num">{{ $n($g['prior']) }}</td></tr>
                    @foreach ($g['items'] as $i)
                        <tr><td style="padding-left:14px">{{ trim($i['code'].' '.$i['name']) }}</td><td class="num">{{ $n($i['actual']) }}</td><td class="num">{{ $n($i['prior']) }}</td></tr>
                    @endforeach
                @endforeach
                <tr class="total"><td>{{ __('Total financing') }}</td><td class="num">{{ $n($financing['actual']) }}</td><td class="num">{{ $n($financing['prior']) }}</td></tr>
            </tbody>
        </table>
    @endif

    @if ($hasUnbooked)
        <h2>{{ __('Not in these figures yet') }}</h2>
        <div class="muted" style="margin-bottom:6px">{{ __('Dated in this period but not booked, so the P&L above leaves them out.') }}</div>
        <table class="cards">
            <tr>
                <td class="card">
                    <h3>{{ __('Unmatched payments') }}</h3>
                    <div class="muted">{{ __('Money that really moved on a wallet or bank account, not yet matched to a transaction.') }}</div>
                    <table style="margin-top:4px">
                        @foreach ([[__('Received'), $in], [__('Paid out'), $paid]] as [$label, $m])
                            <tr>
                                <td>
                                    {{ $label }} <span class="muted">({{ $m['count'] }})</span>
                                    @if (collect($m['currencies'])->contains(fn ($c) => $c['currency'] !== $currency))
                                        <div class="muted">{{ collect($m['currencies'])->map(fn ($c) => $amount($c['amount'], $c['currency']))->implode(' · ') }}</div>
                                    @endif
                                </td>
                                <td class="num">{{ $n($m['total']) }} {{ $currency }}</td>
                            </tr>
                        @endforeach
                        <tr class="total"><td>{{ __('Net') }}</td><td class="num">{{ $n($unbooked['net']) }} {{ $currency }}</td></tr>
                    </table>
                </td>
                <td class="gap"></td>
                <td class="card">
                    <h3>{{ __('Draft transactions') }} <span class="muted">({{ $drafts['count'] }})</span></h3>
                    <div class="muted">{{ __('Written but not posted. What posting them would add:') }}</div>
                    <table style="margin-top:4px">
                        <tr><td>{{ __('Income') }}</td><td class="num">{{ $n($drafts['income']) }} {{ $currency }}</td></tr>
                        <tr><td>{{ __('Costs') }}</td><td class="num">{{ $n($drafts['costs']) }} {{ $currency }}</td></tr>
                        <tr class="total"><td>{{ __('Effect on the result') }}</td><td class="num">{{ $n($drafts['result']) }} {{ $currency }}</td></tr>
                    </table>
                </td>
            </tr>
        </table>
    @endif

    @if ($missing !== [])
        <div class="note">{{ __('Missing exchange rates (left out): :rates', ['rates' => implode(', ', $missing)]) }}</div>
    @endif

    @if ($data['rates'] !== [])
        <h2>{{ __('Converted at monthly average rates') }}</h2>
        <table style="width:auto">
            <tr>
                <th>{{ __('Month') }}</th>
                <th>{{ __('Currencies') }}</th>
                <th class="num">{{ __('Rate') }}</th>
                <th>{{ __('Basis') }}</th>
            </tr>
            @foreach ($data['rates'] as $r)
                <tr>
                    <td>{{ $r['month'] }}</td>
                    <td>{{ $r['from'] }}/{{ $r['to'] }}</td>
                    <td class="num">{{ $r['rate'] }}</td>
                    <td>{{ $basis($r) }}</td>
                </tr>
            @endforeach
        </table>
    @endif
</body>
</html>
