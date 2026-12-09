<?php

namespace App\Mcp\Tools;

use App\Enums\EntityStatus;
use App\Enums\Permission;
use App\Models\Entity;
use App\Models\User;
use App\Support\IsoCodes;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('create-entities')]
#[Description('Add legal entities of the holding (e.g. from a company register extract). Needs entities.manage for all entities. The chart of accounts is installed automatically.')]
class CreateEntitiesTool extends BatchTool
{
    protected function item(array $item, User $user, Request $request): array
    {
        Gate::forUser($user)->authorize(Permission::EntitiesManage->value);
        $upper = fn (string $k) => isset($item[$k]) ? mb_strtoupper(trim((string) $item[$k])) : null;
        $data = $this->validate([...$item, 'code' => $upper('code'), 'country' => $upper('country'), 'functional_currency' => $upper('functional_currency') ?? 'EUR', 'status' => $item['status'] ?? 'active', 'fiscal_year_start_month' => $item['fiscal_year_start_month'] ?? 1], [
            'code' => ['required', 'string', 'max:16', 'regex:/^[A-Z0-9][A-Z0-9_-]*$/', Rule::unique('entities', 'code')],
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'legal_form' => ['nullable', 'string', 'max:64'],
            'country' => ['nullable', Rule::in(IsoCodes::countries())],
            'functional_currency' => ['required', Rule::in(IsoCodes::currencies())],
            'status' => ['required', Rule::enum(EntityStatus::class)],
            'registration_number' => ['nullable', 'string', 'max:64'],
            'tax_id' => ['nullable', 'string', 'max:64'],
            'vat_id' => ['nullable', 'string', 'max:64'],
            'address' => ['nullable', 'string', 'max:1000'],
            'incorporation_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
            'fiscal_year_start_month' => ['required', 'integer', 'between:1,12'],
            'website' => ['nullable', 'url:http,https', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'governing_law' => ['nullable', 'string', 'max:255'],
            'dispute_courts' => ['nullable', 'string', 'max:500'],
        ]);

        // A note becomes the first line of the company's note log.
        $note = trim((string) ($data['notes'] ?? ''));
        unset($data['notes']);
        $entity = Entity::create($data);
        if ($note !== '') {
            $entity->noteLog()->create(['author_id' => $user->id, 'body' => $note]);
        }

        return ['id' => $entity->id, 'code' => $data['code']];
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'code' => $schema->string()->description('Short unique code, e.g. TECH-PT')->required(),
            'name' => $schema->string()->required(),
            'legal_name' => $schema->string(),
            'legal_form' => $schema->string(),
            'country' => $schema->string()->description('ISO alpha-2'),
            'functional_currency' => $schema->string()->description('ISO 4217, default EUR'),
            'registration_number' => $schema->string(),
            'tax_id' => $schema->string(),
            'vat_id' => $schema->string(),
            'address' => $schema->string(),
            'incorporation_date' => $schema->string()->description('YYYY-MM-DD'),
            'fiscal_year_start_month' => $schema->integer(),
            'website' => $schema->string(),
            'email' => $schema->string(),
            'notes' => $schema->string()->description('Added as the first note in the company\'s note log'),
            'governing_law' => $schema->string()->description('Law for its contracts, e.g. "England and Wales"; default the country of incorporation'),
            'dispute_courts' => $schema->string()->description('Courts named in its contracts, e.g. "the courts of Lisbon, Portugal"'),
        ];
    }
}
