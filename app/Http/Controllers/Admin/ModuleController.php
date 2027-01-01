<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Module;
use App\Modules\Modules;
use App\Modules\OpenWork;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Settings → Modules: the parts of the app an owner turns on and off for everyone. */
class ModuleController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->isOwner, 403);

        $names = fn (array $modules, bool $on): array => array_values(array_map(
            fn (Module $m) => $m->label(), array_filter($modules, fn (Module $m) => Modules::on($m) === $on)));

        return Inertia::render('admin/modules', [
            'list' => array_map(fn (Module $m) => [
                'key' => $m->value,
                'name' => $m->label(),
                'description' => $m->description(),
                'stops' => $m->stops(),
                'on' => Modules::on($m),
                'needs' => array_map(fn (Module $n) => $n->label(), $m->requires()),
                // Turned on together with it.
                'needsOff' => $names($m->requires(), false),
                // Must be turned off before it.
                'usedBy' => $names($m->requiredBy(), true),
                'openWork' => Modules::on($m) ? OpenWork::of($m) : ['total' => 0, 'items' => []],
            ], Module::cases()),
        ]);
    }

    public function update(Request $request, Module $module, Modules $modules): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->isOwner, 403);
        $data = $request->validate(['on' => ['required', 'boolean'], 'with_needed' => ['sometimes', 'boolean']]);
        $on = (bool) $data['on'];

        $modules->set($module, $on, $user, (bool) ($data['with_needed'] ?? false));

        Inertia::flash('toast', ['type' => 'success', 'message' => $on
            ? __(':module is on.', ['module' => $module->label()])
            : __(':module is off.', ['module' => $module->label()])]);

        return to_route('modules.index');
    }
}
