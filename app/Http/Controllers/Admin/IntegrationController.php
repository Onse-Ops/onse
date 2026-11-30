<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Integrations\IntegrationAbility;
use App\Integrations\Integrations;
use App\Models\Entity;
use App\Models\Integration;
use App\Models\User;
use App\Support\AdminOptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Sanctum\PersonalAccessToken;

/** Settings → Integrations: tokens for external services (REST API, docs/api.md). */
class IntegrationController extends Controller
{
    public function index(Request $request): Response
    {
        $codes = Entity::query()->pluck('code', 'id');

        return Inertia::render('admin/integrations/index', [
            'integrations' => Integration::query()->with(['creator:id,name', 'user.tokens'])->orderByRaw('revoked_at is not null')->orderBy('name')->get()
                ->map(function (Integration $i) use ($codes) {
                    /** @var PersonalAccessToken|null $token */
                    $token = $i->user->tokens->sortByDesc('id')->first();

                    return [
                        'id' => $i->id,
                        'name' => $i->name,
                        'abilities' => $i->abilities,
                        'entityIds' => $i->entityIds(),
                        'entities' => $i->entityIds() === null ? null : collect($i->entityIds())->map(fn (int $id) => $codes[$id] ?? '?')->values(),
                        'createdBy' => $i->creator?->name,
                        'createdAt' => $i->created_at?->toIso8601String(),
                        'revokedAt' => $i->revoked_at?->toIso8601String(),
                        'lastUsedAt' => $token?->last_used_at?->toIso8601String(),
                        'expiresAt' => $token?->expires_at?->toIso8601String(),
                    ];
                }),
            'abilities' => array_map(fn (IntegrationAbility $a) => ['value' => $a->value, 'label' => $a->label(), 'allEntities' => $a->needsAllEntities()], IntegrationAbility::cases()),
            'entities' => AdminOptions::entities(),
            'apiUrl' => url('/api/v1'),
            'plainToken' => $request->session()->get('integration_token'),
        ]);
    }

    public function store(Request $request, Integrations $integrations): RedirectResponse
    {
        $days = (int) $request->validate(['expires_in_days' => ['required', 'integer', Rule::in([30, 90, 365, 730])]])['expires_in_days'];
        $data = $this->validated($request);
        [$integration, $token] = $integrations->create($data['name'], $data['abilities'], $data['entity_ids'], $days, $this->user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Integration created. Copy its token now.')]);

        return back()->with('integration_token', ['id' => $integration->id, 'token' => $token]);
    }

    public function update(Request $request, Integration $integration, Integrations $integrations): RedirectResponse
    {
        $data = $this->validated($request);
        $integrations->update($integration, $data['name'], $data['abilities'], $data['entity_ids'], $this->user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Integration saved.')]);

        return back();
    }

    public function rotate(Request $request, Integration $integration, Integrations $integrations): RedirectResponse
    {
        $data = $request->validate(['expires_in_days' => ['required', 'integer', Rule::in([30, 90, 365, 730])]]);
        $token = $integrations->rotate($integration, (int) $data['expires_in_days'], $this->user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('New token issued. The old one no longer works.')]);

        return back()->with('integration_token', ['id' => $integration->id, 'token' => $token]);
    }

    public function destroy(Request $request, Integration $integration, Integrations $integrations): RedirectResponse
    {
        abort_if($integration->isRevoked(), 404);
        $integrations->revoke($integration, $this->user($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Integration revoked.')]);

        return back();
    }

    /** @return array{name: string, abilities: list<string>, entity_ids: list<int>|null} */
    private function validated(Request $request): array
    {
        $request->merge(['name' => trim((string) $request->input('name'))]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', Rule::enum(IntegrationAbility::class)],
            'all_entities' => ['required', 'boolean'],
            'entity_ids' => ['nullable', 'array'],
            'entity_ids.*' => ['integer', 'exists:entities,id'],
        ]);

        return [
            'name' => (string) $data['name'],
            'abilities' => array_values(array_map('strval', $data['abilities'])),
            'entity_ids' => $data['all_entities'] ? null : array_values(array_map('intval', $data['entity_ids'] ?? [])),
        ];
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
