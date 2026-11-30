@php
    use App\Ledger\Money;
    use App\People\AgreementRenderer;
    // Currency precision without trailing zeros (crypto is stored with 18 decimals).
    $fmt = fn ($v) => AgreementRenderer::formatAmount(Money::of((string) $v), $line->currency_code);
    $c = $line->currency_code;
    $payments = $line->paymentItems->filter(fn ($i) => $i->payment->reversed_at === null);
@endphp
<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <title>{{ __('Payslip') }} {{ $run->label() }}</title>
    <style>
        @page { margin: 22mm 18mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 11px; line-height: 1.5; color: #111; }
        h1 { font-size: 18px; margin: 0 0 4px; }
        .muted { color: #666; font-size: 9px; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        td, th { text-align: left; padding: 5px 6px; border-bottom: 1px solid #ddd; }
        .num { text-align: right; font-family: "DejaVu Sans Mono", monospace; }
        .total td { font-weight: bold; border-top: 2px solid #111; }
    </style>
</head>
<body>
    <h1>{{ __('Payslip') }} — {{ $run->label() }}</h1>
    <div>{{ $run->entity->legal_name ?? $run->entity->name }}</div>
    <div class="muted">{{ $run->entity->address }}</div>

    <table>
        <tr><th>{{ __('Person') }}</th><td>{{ $line->person->legal_name }}</td></tr>
        @if ($line->engagement)
            <tr><th>{{ __('Engagement') }}</th><td>{{ $line->engagement->title }}</td></tr>
        @endif
        <tr><th>{{ __('Period') }}</th><td>{{ $run->period->toDateString() }} – {{ $run->periodEnd()->toDateString() }}</td></tr>
    </table>

    <table>
        <tr><th>{{ __('Item') }}</th><th class="num">{{ $c }}</th></tr>
        <tr><td>{{ __('Base pay') }}@if ($line->calculation)<div class="muted">{{ $line->calculation }}</div>@endif</td><td class="num">{{ $fmt($line->base) }}</td></tr>
        @foreach (['bonus' => __('Bonus'), 'allowance' => __('Allowance')] as $field => $label)
            @if (! Money::of((string) $line->{$field})->isZero())
                <tr><td>{{ $label }}</td><td class="num">{{ $fmt($line->{$field}) }}</td></tr>
            @endif
        @endforeach
        <tr><td>{{ __('Gross') }}</td><td class="num">{{ $fmt($line->gross()) }}</td></tr>
        @if (! Money::of((string) $line->deduction)->isZero())
            <tr><td>{{ __('Deductions') }}</td><td class="num">−{{ $fmt($line->deduction) }}</td></tr>
        @endif
        <tr class="total"><td>{{ __('Net pay') }}</td><td class="num">{{ $fmt($line->net()) }}</td></tr>
        @if (! Money::of((string) $line->employer_tax)->isZero())
            <tr><td class="muted">{{ __('Employer taxes (paid by the company)') }}</td><td class="num muted">{{ $fmt($line->employer_tax) }}</td></tr>
        @endif
    </table>

    @if ($line->note)
        <p>{{ $line->note }}</p>
    @endif

    <h3>{{ __('Payments') }}</h3>
    @if ($payments->isEmpty())
        <p class="muted">{{ __('Not paid yet.') }}</p>
    @else
        <table>
            @foreach ($payments as $item)
                <tr>
                    <td>{{ $item->payment->date->toDateString() }}</td>
                    <td>{{ $item->payment->moneyAccount->name }}</td>
                    <td class="num">{{ AgreementRenderer::formatAmount(Money::of((string) $item->paid), $item->payment->moneyAccount->currency_code) }} {{ $item->payment->moneyAccount->currency_code }}</td>
                </tr>
            @endforeach
        </table>
    @endif
    <p class="muted">{{ __('Generated :date', ['date' => now()->toDateString()]) }}</p>
</body>
</html>
