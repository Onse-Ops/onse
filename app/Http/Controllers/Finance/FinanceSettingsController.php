<?php

namespace App\Http\Controllers\Finance;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Commitment;
use App\Models\Currency;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class FinanceSettingsController extends Controller
{
    public function edit(): Response
    {
        Gate::authorize(Permission::SettingsManage->value);

        return Inertia::render('finance/settings', [
            'reportingCurrency' => Settings::reportingCurrency(),
            'currencies' => Currency::query()->where('kind', 'fiat')->orderBy('code')->get(['code', 'name', 'is_active']),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        Gate::authorize(Permission::SettingsManage->value);

        $data = $request->validate([
            'reporting_currency' => ['required', Rule::exists('currencies', 'code')->where('kind', 'fiat')],
            'active_currencies' => ['sometimes', 'array'],
            'active_currencies.*' => ['string', Rule::exists('currencies', 'code')->where('kind', 'fiat')],
        ]);

        Settings::set(Settings::REPORTING_CURRENCY, $data['reporting_currency']);

        if (isset($data['active_currencies'])) {
            // Which fiat currencies are fetched daily and offered in pickers;
            // the reporting currency and EUR (the rate pivot) always stay on.
            // Currencies in use stay on too, or their rates would stop.
            $inUse = [
                ...Entity::query()->distinct()->pluck('functional_currency')->all(),
                ...MoneyAccount::query()->distinct()->pluck('currency_code')->all(),
                ...Commitment::query()->whereNotNull('currency_code')->distinct()->pluck('currency_code')->all(),
            ];
            $active = array_unique([...$data['active_currencies'], ...$inUse, $data['reporting_currency'], 'EUR']);
            Currency::query()->where('kind', 'fiat')->update(['is_active' => false]);
            Currency::query()->whereIn('code', $active)->update(['is_active' => true]);
        }

        activity('admin')->event('settings_updated')->withProperties(['reporting_currency' => $data['reporting_currency']])->log('settings_updated');
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Settings saved.')]);

        return back();
    }
}
