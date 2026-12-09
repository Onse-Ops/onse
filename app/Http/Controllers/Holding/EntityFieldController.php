<?php

namespace App\Http\Controllers\Holding;

use App\Enums\EntityFieldType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Entity;
use App\Models\EntityField;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Company fields: extra fields every company gets (e.g. "LEI",
 * "Registered agent", "Annual return due"). Holding-wide entity managers only.
 */
class EntityFieldController extends Controller
{
    public function index(): Response
    {
        Gate::authorize(Permission::EntitiesManage->value);

        $fields = EntityField::query()->ordered()->get();
        // How many companies have a value, so removing one says what it drops.
        $used = array_fill_keys($fields->pluck('id')->all(), 0);
        Entity::query()->whereNotNull('custom_fields')->pluck('custom_fields')->each(function (mixed $values) use (&$used) {
            foreach (array_keys(is_array($values) ? $values : []) as $id) {
                if (isset($used[(int) $id])) {
                    $used[(int) $id]++;
                }
            }
        });

        return Inertia::render('holding/fields', [
            'fields' => $fields->map(fn (EntityField $f) => [
                'id' => $f->id,
                'label' => $f->label,
                'type' => $f->type->value,
                'typeLabel' => $f->type->label(),
                'options' => $f->options ?? [],
                'used' => $used[$f->id] ?? 0,
            ])->values(),
            'types' => EntityFieldType::options(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value);

        EntityField::create([...$this->validated($request), 'position' => (int) EntityField::query()->max('position') + 1]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Field added.')]);

        return back();
    }

    public function update(Request $request, EntityField $field): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value);

        $field->update($this->validated($request, $field));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Field saved.')]);

        return back();
    }

    /** Move a field one place up or down. */
    public function move(Request $request, EntityField $field): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value);

        $direction = $request->validate(['direction' => ['required', Rule::in(['up', 'down'])]])['direction'];
        DB::transaction(function () use ($field, $direction) {
            $ids = EntityField::query()->ordered()->pluck('id')->all();
            $at = array_search($field->id, $ids, true);
            if (! is_int($at)) {
                return;
            }
            $to = $direction === 'up' ? $at - 1 : $at + 1;
            if (! isset($ids[$to])) {
                return;
            }
            [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
            foreach ($ids as $position => $id) {
                EntityField::query()->whereKey($id)->update(['position' => $position]);
            }
        });

        return back();
    }

    /** Removes the field; values already saved on companies are dropped with it. */
    public function destroy(EntityField $field): RedirectResponse
    {
        Gate::authorize(Permission::EntitiesManage->value);

        DB::transaction(function () use ($field) {
            $key = $field->id;
            Entity::query()->whereNotNull('custom_fields')->get()->each(function (Entity $entity) use ($key) {
                $values = $entity->custom_fields ?? [];
                if (array_key_exists($key, $values)) {
                    unset($values[$key]);
                    $entity->update(['custom_fields' => $values === [] ? null : $values]);
                }
            });
            $field->delete();
        });
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Field removed.')]);

        return back();
    }

    /** @return array{label: string, type: string, options: list<string>|null} */
    private function validated(Request $request, ?EntityField $field = null): array
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:80'],
            // The kind of an existing field stays: saved values were checked against it.
            'type' => [$field ? 'nullable' : 'required', Rule::enum(EntityFieldType::class)],
            'options' => ['nullable', 'array', 'max:50'],
            'options.*' => ['string', 'max:80', 'distinct'],
        ]);
        $type = $field !== null ? $field->type : EntityFieldType::from($data['type']);

        $options = array_values(array_unique(array_filter(array_map(fn ($o) => trim((string) $o), $data['options'] ?? []), fn ($o) => $o !== '')));
        if ($type === EntityFieldType::Select && $options === []) {
            throw ValidationException::withMessages(['options' => __('Add at least one choice.')]);
        }

        return [
            'label' => trim($data['label']),
            'type' => $type->value,
            'options' => $type === EntityFieldType::Select ? $options : null,
        ];
    }
}
