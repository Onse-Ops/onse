<?php

namespace App\Mcp\Tools;

use App\Enums\AgreementStatus;
use App\Enums\Permission;
use App\Models\Agreement;
use App\Models\AgreementSigner;
use App\Models\Entity;
use App\Models\User;
use App\Modules\Module;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('pending-signatures')]
#[IsReadOnly]
#[Description('Agreements sent for signature and not yet signed by everyone, with who still has to sign.')]
class PendingSignaturesTool extends OnseTool
{
    public function modules(): array
    {
        return [Module::Agreements];
    }

    protected function run(Request $request, User $user): Response
    {
        $agreements = Agreement::query()->with(['entity:id,code', 'person:id,legal_name,preferred_name', 'counterparty:id,name', 'signers'])
            ->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::AgreementsManage)->select('id'))
            ->whereIn('status', [AgreementStatus::Sent->value, AgreementStatus::PartiallySigned->value])
            ->orderBy('sent_at')->get();

        return $this->json($agreements->map(fn (Agreement $a) => [
            'id' => $a->id, 'title' => $a->title, 'entity' => $a->entity->code, 'person' => $a->person?->displayName(), 'counterparty' => $a->counterparty?->name,
            'status' => $a->status->value, 'sent_at' => $a->sent_at?->toIso8601String(),
            'waiting_for' => $a->signers->whereIn('status', ['pending', 'waiting'])->map(fn (AgreementSigner $s) => $s->name)->values(),
        ])->values()->all());
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
