<?php

namespace App\Http\Controllers\Finance;

use App\Audit\Audit;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Jobs\BackfillExchangeRatesJob;
use App\Ledger\Fx\ExchangeRates;
use App\Ledger\Fx\FetchExchangeRates;
use App\Ledger\Fx\MissingRateException;
use App\Ledger\Money;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Support\Settings;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Daily rates (feeds + manual). Rates are holding-wide, so changing them
 * needs finance.post for all entities.
 */
class ExchangeRateController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless($request->user()->access()->canAnywhere(Permission::FinanceView), 403);

        try {
            $date = $request->filled('date') ? CarbonImmutable::createFromFormat('Y-m-d', (string) $request->query('date'))->startOfDay() : CarbonImmutable::today();
        } catch (Throwable) {
            $date = CarbonImmutable::today();
        }

        $reporting = Settings::reportingCurrency();
        $rates = app(ExchangeRates::class);
        $currencies = FetchExchangeRates::wantedCurrencies()->orderByRaw("case when kind = 'fiat' then 0 else 1 end")->orderBy('code')->get();

        $stored = ExchangeRate::query()->whereDate('date', $date->toDateString())->get()->keyBy('currency_code');

        return Inertia::render('finance/exchange-rates', [
            'date' => $date->toDateString(),
            'reportingCurrency' => $reporting,
            'rows' => $currencies->map(function (Currency $c) use ($stored, $rates, $date, $reporting) {
                $row = $stored->get($c->code);
                try {
                    $effective = $rates->eurValue($c->code, $date);
                    $inReporting = Money::str($rates->rate($c->code, $reporting, $date)->toScale(8, RoundingMode::HalfUp));
                } catch (MissingRateException) {
                    $effective = null;
                    $inReporting = null;
                }

                return [
                    'code' => $c->code,
                    'name' => $c->name,
                    'kind' => $c->kind,
                    'eurValue' => $effective ? Money::str($effective->toScale(10, RoundingMode::HalfUp)) : null,
                    'inReporting' => $inReporting,
                    'source' => $row?->source,
                    'fromEarlierDay' => $row === null && $effective !== null,
                ];
            })->values(),
            'canEdit' => $request->user()->can(Permission::FinancePost->value),
            'backfill' => fn () => $this->backfillStatus(),
        ]);
    }

    /** Load past rates for a range of days, in the background. */
    public function backfill(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can(Permission::FinancePost->value), 403);
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d', 'before_or_equal:to'],
            'to' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);
        $from = CarbonImmutable::parse($data['from'])->startOfDay();
        $to = CarbonImmutable::parse($data['to'])->startOfDay();
        if ($from->diffInDays($to) > 730) {
            throw ValidationException::withMessages(['from' => __('Load at most two years at a time.')]);
        }

        BackfillExchangeRatesJob::start($from, $to, $request->user()->id);
        Audit::log('rates_backfill_started', null, ['from' => $from->toDateString(), 'to' => $to->toDateString()], log: 'finance');
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Loading rates in the background.')]);

        return back();
    }

    /** @return array<string, mixed>|null */
    private function backfillStatus(): ?array
    {
        $status = Cache::get(BackfillExchangeRatesJob::STATUS);

        return is_array($status) ? array_intersect_key($status, array_flip(['state', 'from', 'to', 'total', 'done', 'saved', 'failed', 'started_at', 'finished_at', 'error'])) : null;
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can(Permission::FinancePost->value), 403);

        // Phones type "90,5" (and some paste "1 234,5"): read it as a number.
        if (is_string($request->input('per_eur'))) {
            $request->merge(['per_eur' => str_replace([',', ' ', "\u{00A0}"], ['.', '', ''], trim($request->input('per_eur')))]);
        }
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'currency_code' => ['required', Rule::exists('currencies', 'code'), Rule::notIn(['EUR'])],
            // How many units of the currency one unit of `base` buys (as
            // banks quote it); base defaults to EUR, in which rates are stored.
            'base' => ['nullable', Rule::exists('currencies', 'code'), 'different:currency_code'],
            'per_eur' => ['required', 'numeric', 'gt:0', 'lte:'.ExchangeRates::MAX_PER_EUR],
        ], [], ['per_eur' => __('rate')]);

        $base = $data['base'] ?? 'EUR';
        $eurValue = ExchangeRates::eurValueFromPerEur((string) $data['per_eur']);
        if ($eurValue !== null && $base !== 'EUR') {
            // 1 base = r units → 1 unit = (EUR value of base) / r.
            try {
                $eurValue = app(ExchangeRates::class)->eurValue($base, $data['date'])->multipliedBy($eurValue)->toScale(Money::SCALE, RoundingMode::HalfUp);
            } catch (MissingRateException) {
                throw ValidationException::withMessages(['base' => __('No :base rate for :date either. Quote it against another currency.', ['base' => $base, 'date' => $data['date']])]);
            }
            $eurValue = $eurValue->isZero() ? null : $eurValue;
        }
        if ($eurValue === null) {
            throw ValidationException::withMessages(['per_eur' => __('This rate is out of range.')]);
        }

        $rate = ExchangeRate::query()->where('currency_code', $data['currency_code'])->whereDate('date', $data['date'])->first()
            ?? new ExchangeRate(['currency_code' => $data['currency_code'], 'date' => $data['date']]);
        $rate->fill(['eur_value' => Money::str($eurValue), 'source' => 'manual', 'created_by' => $request->user()->id])->save();

        app(ExchangeRates::class)->flush();
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Rate saved.')]);

        return back();
    }

    public function fetch(Request $request, FetchExchangeRates $fetch): RedirectResponse
    {
        abort_unless($request->user()->can(Permission::FinancePost->value), 403);

        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']]);
        $result = $fetch->handle(CarbonImmutable::parse($data['date'])->startOfDay());
        Audit::log('rates_fetched', null, ['date' => $data['date'], 'saved' => $result['saved'], 'failed' => $result['failed']], log: 'finance');

        Inertia::flash('toast', $result['failed'] === []
            ? ['type' => 'success', 'message' => __(':n rates updated.', ['n' => $result['saved']])]
            : ['type' => 'warning', 'message' => __(':n rates updated; failed: :sources.', ['n' => $result['saved'], 'sources' => implode(', ', $result['failed'])])]);

        return back();
    }

    /**
     * Rate preview for the transaction forms: units of the functional
     * currency per unit of `from` on `date`.
     */
    public function lookup(Request $request, ExchangeRates $rates): JsonResponse
    {
        abort_unless($request->user()->access()->canAnywhere(Permission::FinanceView), 403);

        $data = $request->validate([
            'from' => ['required', 'string', 'max:10'],
            'to' => ['required', 'string', 'max:10'],
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        try {
            return response()->json(['rate' => Money::str($rates->rate($data['from'], $data['to'], $data['date'])->toScale(10, RoundingMode::HalfUp))]);
        } catch (MissingRateException $e) {
            return response()->json(['rate' => null, 'message' => $e->getMessage()]);
        }
    }
}
