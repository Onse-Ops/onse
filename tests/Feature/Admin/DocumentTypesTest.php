<?php

namespace Tests\Feature\Admin;

use App\Documents\DocumentTypes;
use App\Models\Counterparty;
use App\Models\CounterpartyDocument;
use App\Models\DocumentType;
use App\Models\Entity;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Settings → Document types: one list for agreements and files, edited by owners. */
class DocumentTypesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Entity $entity;

    private Counterparty $acme;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('filesystems.documents'));
        $this->owner = $this->owner();
        $this->entity = Entity::factory()->create();
        $this->acme = Counterparty::query()->create(['name' => 'Acme GmbH', 'kind' => 'vendor']);
    }

    /** @param  list<string>  $areas */
    private function add(string $name, array $areas): DocumentType
    {
        $this->actingAs($this->owner)->post(route('document-types.store'), ['name' => $name, 'areas' => $areas])->assertSessionHasNoErrors();

        return DocumentType::query()->latest('id')->firstOrFail();
    }

    private function uploadForAcme(string $type): TestResponse
    {
        return $this->actingAs($this->owner)->post(route('finance.counterparties.documents.store', $this->acme), [
            'entity_id' => $this->entity->id,
            'type' => $type,
            'file' => UploadedFile::fake()->createWithContent('form.pdf', '%PDF-1.4 form'),
        ]);
    }

    public function test_the_former_enums_are_seeded_with_translated_names(): void
    {
        $this->assertSame(21, DocumentType::query()->count());
        $this->assertSame('NDA', DocumentTypes::label('nda'));
        $this->assertContains('employment_contract', DocumentTypes::keys(DocumentTypes::PEOPLE));
        $this->assertNotContains('employment_contract', DocumentTypes::keys(DocumentTypes::COUNTERPARTIES));
        $this->assertContains('incorporation', DocumentTypes::keys(DocumentTypes::COMPANIES));
        // "Other" is offered last.
        $options = DocumentTypes::options(DocumentTypes::COUNTERPARTIES);
        $this->assertSame('other', end($options)['value']);

        app()->setLocale('uk');
        $this->assertSame('Інший документ', DocumentTypes::label('other'));
    }

    public function test_an_added_type_is_offered_only_where_chosen(): void
    {
        $form = $this->add('Supplier form', [DocumentTypes::COUNTERPARTIES]);
        $this->assertSame('supplier_form', $form->key);

        $this->actingAs($this->owner)->get(route('finance.counterparties.show', $this->acme))
            ->assertInertia(fn (Assert $page) => $page->where('documentTypes', fn ($types) => collect($types)->contains('value', 'supplier_form')));
        $this->uploadForAcme('supplier_form')->assertSessionHasNoErrors();
        $this->assertSame('Supplier form', CounterpartyDocument::query()->sole()->displayName());

        // Not a company document type.
        $this->actingAs($this->owner)->post(route('holding.entities.documents.store', $this->entity), [
            'type' => 'supplier_form',
            'file' => UploadedFile::fake()->createWithContent('x.pdf', '%PDF-1.4'),
        ])->assertSessionHasErrors('type');

        // A second type of the same name gets refused, a similar one its own key.
        $this->actingAs($this->owner)->post(route('document-types.store'), ['name' => 'supplier FORM', 'areas' => ['companies']])->assertSessionHasErrors('name');
        $this->assertSame('supplier_form_2', $this->add('Supplier form!', [DocumentTypes::COMPANIES])->key);
    }

    public function test_only_settings_managers_edit_types(): void
    {
        $role = Role::create(['name' => 'legal', 'label' => 'legal']);
        $role->syncPermissions(['agreements.manage', 'finance.post', 'entities.manage']);
        $legal = User::factory()->withRole($role)->create();

        $this->actingAs($legal)->get(route('document-types.index'))->assertForbidden();
        $this->actingAs($legal)->post(route('document-types.store'), ['name' => 'Form', 'areas' => ['counterparties']])->assertForbidden();

        $this->actingAs($this->owner)->get(route('document-types.index'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/document-types')->has('types', 21));
    }

    public function test_a_built_in_type_is_renamed_and_its_translated_name_comes_back(): void
    {
        $nda = DocumentType::query()->where('key', 'nda')->sole();

        $this->actingAs($this->owner)->put(route('document-types.update', $nda), ['name' => 'Confidentiality agreement', 'areas' => ['people', 'counterparties']])->assertSessionHasNoErrors();
        $this->assertSame('Confidentiality agreement', DocumentTypes::label('nda'));

        $this->actingAs($this->owner)->put(route('document-types.update', $nda), ['name' => 'NDA', 'areas' => ['people', 'counterparties']])->assertSessionHasNoErrors();
        $this->assertNull($nda->fresh()?->name);

        // The default in another language counts too.
        $other = DocumentType::query()->where('key', 'other')->sole();
        $this->actingAs($this->owner)->put(route('document-types.update', $other), ['name' => 'Misc', 'areas' => ['counterparties', 'companies']])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->put(route('document-types.update', $other), ['name' => 'Інший документ', 'areas' => ['counterparties', 'companies']])->assertSessionHasNoErrors();
        $this->assertNull($other->fresh()?->name);
    }

    public function test_an_archived_type_stays_on_its_documents_but_is_not_offered(): void
    {
        $this->uploadForAcme('order')->assertSessionHasNoErrors();
        $document = CounterpartyDocument::query()->sole();
        $order = DocumentType::query()->where('key', 'order')->sole();

        $this->actingAs($this->owner)->put(route('document-types.archive', $order), ['archived' => true])->assertSessionHasNoErrors();

        $this->uploadForAcme('order')->assertSessionHasErrors('type');
        $this->actingAs($this->owner)->put(route('finance.counterparties.documents.update', $document), ['type' => 'order', 'title' => 'PO 12'])->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->get(route('finance.counterparties.show', $this->acme))
            ->assertInertia(fn (Assert $page) => $page
                ->where('documents.0.typeLabel', 'Order or statement of work')
                // Still listed for the document that has it, but not for new ones.
                ->where('documentTypes', fn ($types) => collect($types)->contains(fn ($t) => $t['value'] === 'order' && $t['offered'] === false)));

        $this->actingAs($this->owner)->put(route('document-types.archive', $order), ['archived' => false])->assertSessionHasNoErrors();
        $this->uploadForAcme('order')->assertSessionHasNoErrors();
    }

    public function test_what_can_be_removed(): void
    {
        $other = DocumentType::query()->where('key', 'other')->sole();
        $this->actingAs($this->owner)->put(route('document-types.archive', $other), ['archived' => true])->assertSessionHasErrors('type');
        $this->actingAs($this->owner)->put(route('document-types.update', $other), ['name' => 'Misc', 'areas' => ['counterparties']])->assertSessionHasErrors('areas');
        $this->actingAs($this->owner)->delete(route('document-types.destroy', DocumentType::query()->where('key', 'nda')->sole()))->assertSessionHasErrors('type');

        $form = $this->add('Supplier form', [DocumentTypes::COUNTERPARTIES]);
        $this->uploadForAcme('supplier_form')->assertSessionHasNoErrors();
        $this->actingAs($this->owner)->delete(route('document-types.destroy', $form))->assertSessionHasErrors('type');

        $unused = $this->add('Board pack', [DocumentTypes::COMPANIES]);
        $this->actingAs($this->owner)->delete(route('document-types.destroy', $unused))->assertSessionHasNoErrors();
        $this->assertModelMissing($unused);
    }

    public function test_agreements_offer_the_types_of_their_party(): void
    {
        $form = ['entity_id' => $this->entity->id, 'counterparty_id' => $this->acme->id, 'title' => 'Bank form', 'auto_renew' => false, 'sequential' => true,
            'document' => UploadedFile::fake()->createWithContent('form.pdf', '%PDF-1.4 form'), 'signers' => []];

        $this->actingAs($this->owner)->post(route('people.agreements.store'), [...$form, 'type' => 'employment_contract'])->assertSessionHasErrors('type');

        $this->add('Bank form', [DocumentTypes::COUNTERPARTIES]);
        $this->actingAs($this->owner)->post(route('people.agreements.store'), [...$form, 'type' => 'bank_form'])->assertSessionHasNoErrors();

        $this->actingAs($this->owner)->get(route('people.agreements.create', ['counterparty' => $this->acme->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('counterpartyTypes', fn ($types) => collect($types)->contains('value', 'bank_form'))
                ->where('types', fn ($types) => ! collect($types)->contains('value', 'bank_form')));
    }
}
