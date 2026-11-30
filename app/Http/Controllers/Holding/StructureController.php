<?php

namespace App\Http\Controllers\Holding;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\CurrentEntity;
use App\Support\Holding\StructureGraph;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class StructureController extends Controller
{
    public function __invoke(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::EntitiesView), 403);

        try {
            $date = $request->filled('date') ? CarbonImmutable::parse((string) $request->query('date'))->startOfDay() : CarbonImmutable::today();
        } catch (Throwable) {
            $date = CarbonImmutable::today();
        }

        $persons = $request->query('persons', '1') !== '0';

        return Inertia::render('holding/structure', [
            'graph' => StructureGraph::build($user, $date, $persons),
            'date' => $date->toDateString(),
            'showPersons' => $persons,
            'focusEntityId' => CurrentEntity::id($request),
            'canViewPeople' => $user->can(Permission::PeopleView->value),
        ]);
    }
}
