<?php

namespace App\Mcp\Tools;

use App\Enums\AgreementType;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Mcp\Support\Resolve;
use App\Models\Agreement;
use App\Models\Engagement;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('draft-agreements')]
#[Description('Create agreement drafts (contracts, NDAs, policies) with their text, e.g. from an existing contract. Drafts only: people review, add company signers and send them for signature in the app.')]
class DraftAgreementsTool extends BatchTool
{
    protected function item(array $item, User $user, Request $request): array
    {
        $entity = Resolve::entity($user, $item['entity'] ?? null, Permission::AgreementsManage);
        Gate::forUser($user)->authorize(Permission::AgreementsManage->value, $entity);
        $person = Resolve::person($user, $item['person'] ?? '', Permission::PeopleView);
        if (! in_array($entity->id, $person->relatedEntityIds(), true) && ! $user->can(Permission::PeopleView->value)) {
            throw new LedgerException(__('Choose a person connected to this entity.'), 'person');
        }
        $data = $this->validate($item, [
            'type' => ['required', Rule::enum(AgreementType::class)],
            'title' => ['required', 'string', 'max:255'],
            'text' => ['required', 'string', 'max:200000'],
            'effective_date' => ['nullable', 'date_format:Y-m-d'],
            'expiry_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_date'],
        ]);
        $engagement = Engagement::query()->where('person_id', $person->id)->where('entity_id', $entity->id)->latest('start_date')->first();

        // Plain text in, safe HTML out: paragraphs, never markup from the source.
        $html = collect(preg_split("/\R{2,}/", trim($data['text'])) ?: [])
            ->map(fn (string $p) => '<p>'.nl2br(e(trim($p))).'</p>')->implode("\n");
        $agreement = Agreement::query()->create([
            'entity_id' => $entity->id, 'person_id' => $person->id, 'engagement_id' => $engagement?->id,
            'type' => $data['type'], 'title' => $data['title'], 'effective_date' => $data['effective_date'] ?? null, 'expiry_date' => $data['expiry_date'] ?? null,
            'auto_renew' => false, 'sequential' => true, 'created_by' => $user->id,
        ]);
        $agreement->forceFill(['body_html' => '<h1>'.e($data['title'])."</h1>\n".$html])->save();
        if (filled($person->email)) {
            $agreement->signers()->create(['position' => 1, 'role' => 'employee', 'person_id' => $person->id, 'name' => $person->legal_name, 'email' => mb_strtolower((string) $person->email)]);
        }
        activity('people')->causedBy($user)->performedOn($agreement)->event('agreement_created')->withProperties(['via' => 'mcp'])->log('agreement_created');

        return ['id' => $agreement->id, 'url' => route('people.agreements.show', $agreement)];
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->required(),
            'person' => $schema->string()->description('Email, exact name or id')->required(),
            'type' => $schema->string()->enum(array_map(fn ($c) => $c->value, AgreementType::cases()))->required(),
            'title' => $schema->string()->required(),
            'text' => $schema->string()->description('Plain text; blank lines separate paragraphs')->required(),
            'effective_date' => $schema->string(),
            'expiry_date' => $schema->string(),
        ];
    }
}
