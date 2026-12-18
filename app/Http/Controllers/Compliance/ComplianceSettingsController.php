<?php

namespace App\Http\Controllers\Compliance;

use App\Audit\Audit;
use App\Compliance\ComplianceSettings;
use App\Enums\ComplianceRequirement;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Settings → Compliance: the beneficial-owner threshold and what each role provides. */
class ComplianceSettingsController extends Controller
{
    public function edit(): Response
    {
        Gate::authorize(Permission::ComplianceManage->value);

        return Inertia::render('compliance/settings', [
            'settings' => ComplianceSettings::all(),
            'requirements' => ComplianceRequirement::options(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        Gate::authorize(Permission::ComplianceManage->value);

        $keys = Rule::in(array_map(fn (ComplianceRequirement $r) => $r->value, ComplianceRequirement::cases()));
        $data = $request->validate([
            'ubo_threshold' => ['required', 'integer', 'min:1', 'max:100'],
            'address_max_age_months' => ['nullable', 'integer', 'min:1', 'max:36'],
            'directors_manage' => ['required', 'boolean'],
            'officer' => ['present', 'array'],
            'officer.*' => ['string', $keys],
            'owner' => ['present', 'array'],
            'owner.*' => ['string', $keys],
        ]);

        $before = ComplianceSettings::all();
        ComplianceSettings::save([
            'ubo_threshold' => (int) $data['ubo_threshold'],
            'address_max_age_months' => isset($data['address_max_age_months']) ? (int) $data['address_max_age_months'] : null,
            'directors_manage' => (bool) $data['directors_manage'],
            'officer' => array_values($data['officer']),
            'owner' => array_values($data['owner']),
        ]);
        Audit::log('settings_updated', null, ['setting' => 'compliance', 'old' => $before, 'new' => ComplianceSettings::all()], $request->user(), 'compliance');
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Compliance settings saved.')]);

        return back();
    }
}
