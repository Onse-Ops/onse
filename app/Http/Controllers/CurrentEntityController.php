<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\Entity;
use App\Support\CurrentEntity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class CurrentEntityController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $data = $request->validate(['entity_id' => ['nullable', 'integer']]);

        $entity = isset($data['entity_id']) ? Entity::query()->whereKey($data['entity_id'])->firstOrFail() : null;

        if ($entity !== null) {
            Gate::authorize(Permission::EntitiesView->value, $entity);
        }

        CurrentEntity::set($request, $entity);

        return back();
    }
}
