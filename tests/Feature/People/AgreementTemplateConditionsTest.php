<?php

namespace Tests\Feature\People;

use App\Models\Agreement;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\Person;
use App\People\AgreementRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AgreementTemplateConditionsTest extends TestCase
{
    use RefreshDatabase;

    private function agreement(string $title = 'CTO', array $fields = [], bool $withPay = false): Agreement
    {
        $entity = Entity::factory()->create();
        $person = Person::factory()->create(['legal_name' => 'Jane Roe', 'tax_id' => 'TAX-1']);
        $engagement = Engagement::query()->create(['person_id' => $person->id, 'entity_id' => $entity->id, 'type' => 'contractor', 'title' => $title, 'start_date' => '2026-01-01']);
        $pay = $withPay ? $engagement->compensations()->create(['amount' => '45', 'currency_code' => 'EUR', 'period' => 'hourly', 'effective_from' => '2026-01-01']) : null;

        return Agreement::query()->create([
            'entity_id' => $entity->id, 'person_id' => $person->id, 'engagement_id' => $engagement->id, 'compensation_id' => $pay?->id,
            'type' => 'service_agreement', 'title' => 'CSA', 'auto_renew' => false, 'sequential' => true, 'fields' => $fields,
        ]);
    }

    private function render(string $template, Agreement $agreement, array $withheld = []): string
    {
        return app(AgreementRenderer::class)->render($template, $agreement, $withheld);
    }

    public function test_the_first_matching_branch_is_kept(): void
    {
        $template = 'A{{#if engagement.title = "CEO"}}ceo{{#elseif engagement.title = "Chief Technology Officer", " cto "}}cto {{person.legal_name}}{{#else}}other{{/if}}Z';

        $this->assertSame('Acto Jane RoeZ', $this->render($template, $this->agreement('CTO')));
        $this->assertSame('AceoZ', $this->render($template, $this->agreement('ceo')));
        $this->assertSame('AotherZ', $this->render($template, $this->agreement('Designer')));
        // No branch and no else: the block disappears.
        $this->assertSame('AZ', $this->render('A{{#if engagement.title = "QA"}}qa{{/if}}Z', $this->agreement('CTO')));
    }

    public function test_blocks_nest_and_bare_conditions_test_for_a_value(): void
    {
        $template = '{{#if engagement.title = "CTO"}}[{{#if fill.repo}}repo {{fill.repo}}{{#else}}no repo{{/if}}]{{/if}}';

        $this->assertSame('[repo acme/app]', $this->render($template, $this->agreement('CTO', ['repo' => 'acme/app'])));
        $this->assertSame('[no repo]', $this->render($template, $this->agreement('CTO')));
        $this->assertSame(['repo'], AgreementRenderer::fills($template));
        // Quotes as an HTML editor writes them.
        $this->assertSame('yes', $this->render('{{#if engagement.title = &quot;CTO&quot;}}yes{{/if}}', $this->agreement('CTO')));
    }

    public function test_a_condition_on_a_withheld_field_stays_for_the_sender(): void
    {
        $agreement = $this->agreement('CTO', withPay: true);
        $template = '{{#if engagement.title = "CTO"}}{{#if person.tax_id = "TAX-1"}}taxed{{#else}}other{{/if}}{{/if}} {{person.legal_name}}';

        $draft = $this->render($template, $agreement, AgreementRenderer::SENSITIVE);
        // The outer block resolves; the inner one is left untouched (nothing leaks either way).
        $this->assertSame('{{#if person.tax_id = "TAX-1"}}taxed{{#else}}other{{/if}} Jane Roe', $draft);
        $this->assertSame(['person.tax_id'], app(AgreementRenderer::class)->unresolved($draft));

        // Someone who may see it fills it on sending.
        $this->assertSame('taxed Jane Roe', $this->render($draft, $agreement));
    }

    public function test_long_contracts_render_in_full(): void
    {
        // Big enough to break a backtracking regex (which then returns nothing).
        $clauses = str_repeat('<p>The Consultant shall perform the Services with due care.</p>', 3000);
        $template = '<h1>Agreement</h1>'.$clauses.'{{#if engagement.title = "QA"}}qa'.$clauses.'{{#elseif engagement.title = "CTO"}}cto'.$clauses.'{{/if}}<p>End</p>';

        $out = $this->render($template, $this->agreement('CTO'));

        $this->assertStringStartsWith('<h1>Agreement</h1>', $out);
        $this->assertStringContainsString('</p>cto<p>', $out);
        $this->assertStringNotContainsString('qa', $out);
        $this->assertStringEndsWith('<p>End</p>', $out);
        $this->assertSame(strlen($clauses) * 2 + strlen('<h1>Agreement</h1>cto<p>End</p>'), strlen($out));
    }

    public function test_unknown_fields_in_conditions_stay_visible(): void
    {
        $template = '{{#if engagement.titel = "CTO"}}x{{/if}}';

        $this->assertSame($template, $this->render($template, $this->agreement()));
    }

    public function test_labels_are_english_whatever_the_authors_language(): void
    {
        app()->setLocale('uk');

        $values = app(AgreementRenderer::class)->values($this->agreement(withPay: true));

        $this->assertSame('per hour', $values['compensation.period']);
        $this->assertSame('uk', app()->getLocale());
    }
}
