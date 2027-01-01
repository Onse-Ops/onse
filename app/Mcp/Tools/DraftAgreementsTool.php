<?php

namespace App\Mcp\Tools;

use App\Documents\DocumentTypes;
use App\Enums\Permission;
use App\Ledger\LedgerException;
use App\Mcp\Support\Resolve;
use App\Models\Agreement;
use App\Models\AgreementTemplate;
use App\Models\Compensation;
use App\Models\Engagement;
use App\Models\User;
use App\Modules\Module;
use App\People\AgreementRenderer;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('draft-agreements')]
#[Description('Create agreement drafts (contracts, NDAs, policies): either from an agreement template (by name or id; the person, entity, engagement and pay fill its merge fields, and `fields` fills its {{fill.name}} blanks) or with your own text, e.g. from an existing contract. Drafts only: people review, add company signers and send them for signature in the app. reference-data lists the templates and the blanks each asks for.')]
class DraftAgreementsTool extends BatchTool
{
    public function modules(): array
    {
        return [Module::Agreements];
    }

    protected function item(array $item, User $user, Request $request): array
    {
        $entity = Resolve::entity($user, $item['entity'] ?? null, Permission::AgreementsManage);
        Gate::forUser($user)->authorize(Permission::AgreementsManage->value, $entity);
        $person = Resolve::person($user, $item['person'] ?? '', Permission::PeopleView);
        if (! in_array($entity->id, $person->relatedEntityIds(), true) && ! $user->can(Permission::PeopleView->value)) {
            throw new LedgerException(__('Choose a person connected to this entity.'), 'person');
        }
        $data = $this->validate($item, [
            'type' => ['required', DocumentTypes::rule(DocumentTypes::PEOPLE)],
            'title' => ['required', 'string', 'max:255'],
            'template' => ['nullable'],
            'text' => ['required_without:template', 'nullable', 'string', 'max:200000'],
            'fields' => ['nullable', 'array', 'max:50'],
            'fields.*' => ['nullable', 'string', 'max:1000'],
            'effective_date' => ['nullable', 'date_format:Y-m-d'],
            'expiry_date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_date'],
        ]);
        $engagement = Engagement::query()->where('person_id', $person->id)->where('entity_id', $entity->id)->latest('start_date')->first();
        $template = filled($data['template'] ?? null) ? $this->template($data['template'], $data['type']) : null;
        $fields = [];
        foreach ((array) ($data['fields'] ?? []) as $name => $value) {
            if (is_string($name) && preg_match('/^[a-z_]+$/', $name) === 1 && filled($value)) {
                $fields[$name] = trim((string) $value);
            }
        }
        $compensation = $engagement ? Compensation::query()->where('engagement_id', $engagement->id)
            ->whereDate('effective_from', '<=', today())->where(fn ($q) => $q->whereNull('effective_to')->orWhereDate('effective_to', '>=', today()))
            ->latest('effective_from')->first() : null;

        $agreement = Agreement::query()->create([
            'entity_id' => $entity->id, 'person_id' => $person->id, 'engagement_id' => $engagement?->id, 'compensation_id' => $template ? $compensation?->id : null,
            'template_id' => $template?->id, 'fields' => $template && $fields !== [] ? $fields : null,
            'type' => $data['type'], 'title' => $data['title'], 'effective_date' => $data['effective_date'] ?? null, 'expiry_date' => $data['expiry_date'] ?? null,
            'auto_renew' => false, 'sequential' => true, 'created_by' => $user->id,
        ]);

        if ($template !== null) {
            $renderer = app(AgreementRenderer::class);
            $body = $renderer->renderAndRecord($template->body, $agreement, AgreementRenderer::withheldFor($user, $agreement));
            $agreement->forceFill(['body_html' => $body, 'filled_sensitive' => $agreement->filled_sensitive])->save();
            $missing = $renderer->unresolved($body);
        } else {
            // Plain text in, safe HTML out: paragraphs, never markup from the source.
            $html = collect(preg_split("/\R{2,}/", trim((string) $data['text'])) ?: [])
                ->map(fn (string $p) => '<p>'.nl2br(e(trim($p))).'</p>')->implode("\n");
            $agreement->forceFill(['body_html' => '<h1>'.e($data['title'])."</h1>\n".$html])->save();
            $missing = [];
        }
        if (filled($person->email)) {
            $agreement->signers()->create(['position' => 1, 'role' => 'employee', 'person_id' => $person->id, 'name' => $person->legal_name, 'email' => mb_strtolower((string) $person->email)]);
        }
        activity('people')->causedBy($user)->performedOn($agreement)->event('agreement_created')->withProperties(['via' => 'mcp'])->log('agreement_created');

        return array_filter([
            'id' => $agreement->id, 'url' => route('people.agreements.show', $agreement),
            // Blanks left in the text: fill them in the app or resend with `fields`.
            'unfilled' => $missing !== [] ? $missing : null,
        ]);
    }

    private function template(mixed $ref, string $type): AgreementTemplate
    {
        $ref = trim((string) (is_scalar($ref) ? $ref : ''));
        $query = AgreementTemplate::query()->where('is_active', true);
        $template = ctype_digit($ref) ? (clone $query)->whereKey((int) $ref)->first() : null;
        $template ??= (clone $query)->whereRaw('lower(name) = ?', [mb_strtolower($ref)])->first();

        return $template ?? throw new LedgerException(__('No active agreement template “:name”.', ['name' => $ref]), 'template');
    }

    protected function itemSchema(JsonSchema $schema): array
    {
        return [
            'entity' => $schema->string()->required(),
            'person' => $schema->string()->description('Email, exact name or id')->required(),
            'type' => $schema->string()->description('A key from reference-data agreement_types, e.g. service_agreement')->required(),
            'title' => $schema->string()->required(),
            'template' => $schema->string()->description('Agreement template name or id (instead of text)'),
            'fields' => $schema->object()->description('Values for the template\'s {{fill.name}} blanks, e.g. {"project_name": "Atlas"}'),
            'text' => $schema->string()->description('Plain text; blank lines separate paragraphs (when no template)'),
            'effective_date' => $schema->string(),
            'expiry_date' => $schema->string(),
        ];
    }
}
