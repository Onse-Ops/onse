<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Models\Person;
use App\Models\User;
use App\People\PeopleAccess;
use App\Support\IsoCodes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('upsert-people')]
#[Description('Add people (employees, contractors, owners, directors) from a list, or update those matched by email. Personal identifiers (tax_id, date_of_birth, address) are stored encrypted. New people need global people.manage; otherwise add them with add-engagements.')]
class UpsertPeopleTool extends BatchTool
{
    protected function item(array $item, User $user, Request $request): array
    {
        $email = isset($item['email']) && trim((string) $item['email']) !== '' ? mb_strtolower(trim((string) $item['email'])) : null;
        $existing = $email ? Person::query()->whereRaw('lower(email) = ?', [$email])->first() : null;
        if ($existing ? ! PeopleAccess::can($user, $existing, Permission::PeopleManage) : ! $user->can(Permission::PeopleManage->value)) {
            throw new AuthorizationException;
        }
        $data = $this->validate([...$item, 'email' => $email, 'citizenship' => isset($item['citizenship']) ? mb_strtoupper((string) $item['citizenship']) : null, 'tax_residency' => isset($item['tax_residency']) ? mb_strtoupper((string) $item['tax_residency']) : null], [
            'legal_name' => [$existing ? 'nullable' : 'required', 'string', 'max:255'],
            'preferred_name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('persons', 'email')->ignore($existing?->id)],
            'phone' => ['nullable', 'string', 'max:64'],
            'citizenship' => ['nullable', Rule::in(IsoCodes::countries())],
            'tax_residency' => ['nullable', Rule::in(IsoCodes::countries())],
            'emergency_contact' => ['nullable', 'string', 'max:500'],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before:today'],
            'tax_id' => ['nullable', 'string', 'max:64'],
            'address' => ['nullable', 'string', 'max:1000'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $data = array_filter($data, fn ($v) => $v !== null);

        if ($existing) {
            $existing->update($data);

            return ['id' => $existing->id, 'action' => 'updated'];
        }

        return ['id' => Person::query()->create($data)->id, 'action' => 'created'];
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'legal_name' => $schema->string()->required(),
            'preferred_name' => $schema->string(),
            'email' => $schema->string()->description('Used to find an existing person'),
            'phone' => $schema->string(),
            'citizenship' => $schema->string()->description('ISO alpha-2'),
            'tax_residency' => $schema->string()->description('ISO alpha-2: where they pay taxes'),
            'emergency_contact' => $schema->string(),
            'date_of_birth' => $schema->string()->description('YYYY-MM-DD'),
            'tax_id' => $schema->string(),
            'address' => $schema->string(),
            'notes' => $schema->string(),
        ];
    }
}
