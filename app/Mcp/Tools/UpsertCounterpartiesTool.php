<?php

namespace App\Mcp\Tools;

use App\Enums\CounterpartyKind;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Models\Counterparty;
use App\Models\User;
use App\Support\IsoCodes;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('upsert-counterparties')]
#[Description('Add vendors/customers from a list (e.g. a supplier sheet), or update existing ones matched by name. Fields: name, kind, website, login (email/username on their site; never passwords), email, tax_id, country, notes.')]
class UpsertCounterpartiesTool extends BatchTool
{
    protected function item(array $item, User $user, Request $request): array
    {
        if (! $user->access()->canAnywhere(Permission::FinancePost)) {
            throw new AuthorizationException;
        }
        // Blank cells of a sheet mean "not given", like the web form's NULLs.
        $item = array_map(fn ($v) => is_string($v) && trim($v) === '' ? null : (is_string($v) ? trim($v) : $v), $item);
        $existing = Counterparty::query()->whereRaw('lower(name) = ?', [mb_strtolower(trim((string) ($item['name'] ?? '')))])->first();
        $website = trim((string) ($item['website'] ?? ''));
        $data = $this->validate([
            ...$item,
            'name' => trim((string) ($item['name'] ?? '')),
            'kind' => $item['kind'] ?? $existing?->kind->value ?? 'vendor',
            'country' => isset($item['country']) ? mb_strtoupper((string) $item['country']) : null,
            'website' => $website === '' ? null : (preg_match('#^https?://#i', $website) ? $website : "https://{$website}"),
        ], [
            'name' => ['required', 'string', 'max:255'],
            'kind' => ['required', Rule::enum(CounterpartyKind::class)],
            'website' => ['nullable', 'url:http,https', 'max:255'],
            'login' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'tax_id' => ['nullable', 'string', 'max:64'],
            'country' => ['nullable', Rule::in(IsoCodes::countries())],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        // Only overwrite what the document provides.
        $data = array_filter($data, fn ($v) => $v !== null);

        if ($existing?->archived_at !== null) {
            throw new LedgerException(__('“:name” is archived. Restore it in the app first.', ['name' => $existing->name]), 'name');
        }
        if ($existing) {
            // Matched case-insensitively: keep the stored spelling of the name.
            unset($data['name']);
            $existing->update($data);

            return ['id' => $existing->id, 'action' => 'updated'];
        }

        return ['id' => Counterparty::query()->create($data)->id, 'action' => 'created'];
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required(),
            'kind' => $schema->string()->enum(['vendor', 'customer', 'both', 'other']),
            'website' => $schema->string(),
            'login' => $schema->string()->description('Email or username used on their site (never a password).'),
            'email' => $schema->string(),
            'tax_id' => $schema->string(),
            'country' => $schema->string()->description('ISO 3166 alpha-2, e.g. PT'),
            'notes' => $schema->string(),
        ];
    }
}
