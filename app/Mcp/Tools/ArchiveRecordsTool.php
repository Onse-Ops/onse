<?php

namespace App\Mcp\Tools;

use App\Actions\SetArchived;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Mcp\Support\Resolve;
use App\Models\Counterparty;
use App\Models\MoneyAccount;
use App\Models\Person;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('archive-records')]
#[Description('Archive (or restore with archived: false) a counterparty, a money account or a person. Archived records disappear from pickers and lookups; nothing is deleted and the books keep them. A posted entry on an archived money account cannot be made: restore it first. Name a counterparty by id or exact name, a money account by id or entity + name/IBAN, a person by id, email or exact name. Restoring needs the id of an archived account or person.')]
class ArchiveRecordsTool extends BatchTool
{
    public const KINDS = ['counterparty', 'money_account', 'person'];

    protected function item(array $item, User $user, Request $request): array
    {
        $data = $this->validate([...$item, 'archived' => $item['archived'] ?? true], [
            'kind' => ['required', 'in:'.implode(',', self::KINDS)],
            'id' => ['nullable', 'integer'],
            'name' => ['nullable', 'string', 'max:255'],
            'archived' => ['required', 'boolean'],
        ]);
        $archived = (bool) $data['archived'];
        $archive = app(SetArchived::class);

        $model = match ($data['kind']) {
            'counterparty' => $archive->counterparty($user, $this->counterparty($user, $data), $archived),
            'money_account' => $archive->moneyAccount($user, isset($data['id'])
                ? MoneyAccount::query()->whereKey((int) $data['id'])->first() ?? throw new AuthorizationException
                : Resolve::moneyAccount(Resolve::entity($user, $item['entity'] ?? null, Permission::FinancePost), $data['name'] ?? '', 'name'), $archived),
            default => $archive->person($user, isset($data['id'])
                ? Person::query()->whereKey((int) $data['id'])->first() ?? throw new AuthorizationException
                : Resolve::person($user, $data['name'] ?? '', Permission::PeopleManage, 'name'), $archived),
        };

        return ['kind' => $data['kind'], 'id' => $model->id, 'archived' => $model->archived_at !== null];
    }

    /**
     * By id or exact name (case-insensitive), archived ones included so they
     * can be restored. Without the right to archive, no lookup (no probing).
     *
     * @param  array<string, mixed>  $data
     */
    private function counterparty(User $user, array $data): Counterparty
    {
        if (! $user->access()->canAnywhere(Permission::FinancePost)) {
            throw new AuthorizationException;
        }
        $ref = trim((string) ($data['id'] ?? $data['name'] ?? ''));
        if ($ref === '') {
            throw new LedgerException(__('Name the counterparty (name or id).'), 'name');
        }
        $found = (isset($data['id']) ? Counterparty::query()->whereKey((int) $data['id'])->first() : null)
            ?? Counterparty::query()->whereRaw('lower(name) = ?', [mb_strtolower($ref)])->first();

        return $found ?? throw new LedgerException(__('No counterparty “:ref”.', ['ref' => $ref]), 'name');
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'kind' => $schema->string()->enum(self::KINDS)->required(),
            'id' => $schema->integer()->description('Record id.'),
            'name' => $schema->string()->description('Instead of the id: counterparty name, money account name/IBAN (with entity), person email or exact name.'),
            'entity' => $schema->string()->description('Entity code of a money account named by name.'),
            'archived' => $schema->boolean()->description('true = archive (default), false = restore.'),
        ];
    }
}
