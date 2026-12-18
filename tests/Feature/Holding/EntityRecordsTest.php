<?php

namespace Tests\Feature\Holding;

use App\Actions\Holding\DeleteEntity;
use App\Models\Entity;
use App\Models\EntityDocument;
use App\Models\EntityField;
use App\Models\EntityNote;
use App\Models\Role;
use App\Models\User;
use App\Notifications\EntityDocumentExpiring;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Company documents, the note log and custom company fields. */
class EntityRecordsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('filesystems.documents'));
    }

    private function userWith(Entity $entity, array $permissions, string $name = 'ent-role'): User
    {
        $role = Role::create(['name' => $name, 'label' => $name]);
        $role->syncPermissions($permissions);

        return User::factory()->withRole($role, $entity)->create();
    }

    private function upload(User $user, Entity $entity, array $data = []): EntityDocument
    {
        $this->actingAs($user)->post(route('holding.entities.documents.store', $entity), [
            'type' => 'incorporation',
            'file' => UploadedFile::fake()->createWithContent('certificate.pdf', '%PDF-1.4 certificate'),
            ...$data,
        ])->assertSessionHasNoErrors();

        return EntityDocument::query()->latest('id')->firstOrFail();
    }

    public function test_a_manager_uploads_an_encrypted_document_that_readers_can_open(): void
    {
        $entity = Entity::factory()->create();
        $manager = $this->userWith($entity, ['entities.view', 'entities.manage'], 'ent-manager');
        $reader = $this->userWith($entity, ['entities.view'], 'ent-reader');

        $document = $this->upload($manager, $entity, ['title' => 'Certificate 2021', 'issued_on' => '2021-03-15']);

        $stored = Storage::disk((string) config('filesystems.documents'))->get($document->path);
        $this->assertStringNotContainsString('certificate', (string) $stored);
        $this->assertSame('%PDF-1.4 certificate', Crypt::decryptString((string) $stored));
        $this->assertSame('Certificate 2021', $document->displayName());

        $response = $this->actingAs($reader)->get(route('holding.entities.documents.show', $document))->assertOk();
        $this->assertSame('%PDF-1.4 certificate', $response->getContent());
        $this->assertStringStartsWith('inline;', (string) $response->headers->get('Content-Disposition'));

        $this->actingAs($reader)->get(route('holding.entities.show', $entity))->assertInertia(fn (Assert $page) => $page
            ->where('documents.0.name', 'Certificate 2021')
            ->where('documents.0.issuedOn', '2021-03-15'));

        // Readers can't change anything.
        $this->actingAs($reader)->post(route('holding.entities.documents.store', $entity), [
            'type' => 'other', 'file' => UploadedFile::fake()->createWithContent('x.pdf', 'x'),
        ])->assertForbidden();
        $this->actingAs($reader)->delete(route('holding.entities.documents.destroy', $document))->assertForbidden();
    }

    public function test_other_companies_documents_stay_hidden(): void
    {
        $entity = Entity::factory()->create();
        $other = Entity::factory()->create();
        $document = $this->upload($this->owner(), $entity);
        $outsider = $this->userWith($other, ['entities.view', 'entities.manage']);

        $this->actingAs($outsider)->get(route('holding.entities.documents.show', $document))->assertForbidden();
        $this->actingAs($outsider)->put(route('holding.entities.documents.update', $document), ['type' => 'other'])->assertForbidden();
    }

    public function test_a_batch_file_arrives_uncategorised_named_after_the_file_without_a_toast(): void
    {
        $entity = Entity::factory()->create();
        $manager = $this->userWith($entity, ['entities.view', 'entities.manage'], 'ent-manager');

        $this->actingAs($manager)->post(route('holding.entities.documents.store', $entity), [
            'file' => UploadedFile::fake()->createWithContent('Register extract 2026.pdf', '%PDF-1.4 extract'),
            'batch' => 1,
        ])->assertSessionHasNoErrors()->assertSessionMissing('inertia.flash_data');

        $document = EntityDocument::query()->latest('id')->firstOrFail();
        $this->assertSame('other', $document->type->value);
        $this->assertSame('Register extract 2026', $document->title);

        // Sorting it later keeps the name; a typed upload without a name gets none.
        $this->actingAs($manager)->put(route('holding.entities.documents.update', $document), [
            'type' => 'register_extract', 'title' => $document->title,
        ])->assertSessionHasNoErrors();
        $this->assertSame('register_extract', $document->fresh()?->type->value);
        $this->assertNull($this->upload($manager, $entity)->title);
        $this->assertNotEmpty(session('inertia.flash_data'), 'a single upload still says so');

        // An empty type is still refused rather than defaulted.
        $this->actingAs($manager)->post(route('holding.entities.documents.store', $entity), [
            'type' => '', 'file' => UploadedFile::fake()->createWithContent('a.pdf', '%PDF-1.4 a'),
        ])->assertSessionHasErrors('type');
    }

    public function test_upload_validation(): void
    {
        $entity = Entity::factory()->create();

        $this->actingAs($this->owner())->post(route('holding.entities.documents.store', $entity), [
            'type' => 'nope',
            'issued_on' => '2026-05-01',
            'expires_on' => '2026-01-01',
            'file' => UploadedFile::fake()->createWithContent('run.html', '<script>'),
        ])->assertSessionHasErrors(['type', 'expires_on', 'file']);
        $this->assertSame(0, EntityDocument::query()->count());
    }

    public function test_editing_the_expiry_date_rearms_the_reminder_and_removal_deletes_the_file(): void
    {
        $owner = $this->owner();
        $entity = Entity::factory()->create();
        $document = $this->upload($owner, $entity, ['expires_on' => now()->addDays(10)->toDateString()]);
        $document->forceFill(['expiry_reminded_at' => now()])->save();

        $this->actingAs($owner)->put(route('holding.entities.documents.update', $document), [
            'type' => 'licence', 'expires_on' => now()->addYear()->toDateString(),
        ])->assertSessionHasNoErrors();
        $document->refresh();
        $this->assertSame('licence', $document->type->value);
        $this->assertNull($document->expiry_reminded_at);

        $path = $document->path;
        $this->actingAs($owner)->delete(route('holding.entities.documents.destroy', $document))->assertSessionHasNoErrors();
        $this->assertModelMissing($document);
        Storage::disk((string) config('filesystems.documents'))->assertMissing($path);
    }

    public function test_managers_hear_once_about_documents_expiring_within_30_days(): void
    {
        Notification::fake();
        $owner = $this->owner();
        $entity = Entity::factory()->create();
        $manager = $this->userWith($entity, ['entities.view', 'entities.manage'], 'ent-manager');
        $reader = $this->userWith($entity, ['entities.view'], 'ent-reader');
        $soon = $this->upload($owner, $entity, ['expires_on' => now()->addDays(20)->toDateString()]);
        $this->upload($owner, $entity, ['expires_on' => now()->addDays(60)->toDateString()]);
        $this->upload($owner, $entity, ['expires_on' => now()->subDay()->toDateString()]);

        $this->artisan('entities:document-reminders')->assertSuccessful();
        $this->artisan('entities:document-reminders')->assertSuccessful();

        Notification::assertSentToTimes($manager, EntityDocumentExpiring::class, 1);
        Notification::assertSentToTimes($owner, EntityDocumentExpiring::class, 1);
        Notification::assertNotSentTo($reader, EntityDocumentExpiring::class);
        $this->assertNotNull($soon->refresh()->expiry_reminded_at);
    }

    public function test_the_note_log(): void
    {
        $entity = Entity::factory()->create();
        $anna = $this->userWith($entity, ['entities.view', 'entities.manage'], 'ent-manager');
        $bob = User::factory()->withRole(Role::query()->where('name', 'ent-manager')->sole(), $entity)->create();
        $reader = $this->userWith($entity, ['entities.view'], 'ent-reader');

        $this->actingAs($anna)->post(route('holding.entities.notes.store', $entity), ['body' => 'Registry wants the UBO form'])
            ->assertSessionHasNoErrors();
        $note = EntityNote::query()->sole();
        $this->assertSame($anna->id, $note->author_id);

        $this->actingAs($reader)->post(route('holding.entities.notes.store', $entity), ['body' => 'x'])->assertForbidden();
        $this->actingAs($bob)->put(route('holding.entities.notes.update', $note), ['body' => 'changed'])->assertForbidden();
        $this->actingAs($bob)->delete(route('holding.entities.notes.destroy', $note))->assertForbidden();

        $this->actingAs($anna)->put(route('holding.entities.notes.update', $note), ['body' => 'Sent the UBO form'])->assertSessionHasNoErrors();
        $this->assertSame('Sent the UBO form', $note->refresh()->body);

        $this->actingAs($reader)->get(route('holding.entities.show', $entity))->assertInertia(fn (Assert $page) => $page
            ->where('notes.0.body', 'Sent the UBO form')
            ->where('notes.0.author', $anna->name)
            ->where('notes.0.canEdit', false)
            ->where('notes.0.canDelete', false));

        // A holding-wide manager may tidy up anyone's notes.
        $this->actingAs($this->owner())->delete(route('holding.entities.notes.destroy', $note))->assertSessionHasNoErrors();
        $this->assertModelMissing($note);
    }

    public function test_custom_fields_are_defined_in_settings_and_filled_on_the_entity(): void
    {
        $owner = $this->owner();
        $entity = Entity::factory()->create();

        $this->actingAs($owner)->post(route('holding.fields.store'), ['label' => 'LEI', 'type' => 'text'])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('holding.fields.store'), ['label' => 'Tier', 'type' => 'select', 'options' => []])
            ->assertSessionHasErrors('options');
        $this->actingAs($owner)->post(route('holding.fields.store'), ['label' => 'Tier', 'type' => 'select', 'options' => ['A', 'B']])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('holding.fields.store'), ['label' => 'Audited', 'type' => 'yes_no'])->assertSessionHasNoErrors();
        [$lei, $tier, $audited] = EntityField::query()->ordered()->get()->all();

        $payload = fn (array $custom) => [
            'code' => $entity->code, 'name' => $entity->name, 'functional_currency' => $entity->functional_currency,
            'status' => 'active', 'fiscal_year_start_month' => 1, 'custom_fields' => $custom,
        ];
        $this->actingAs($owner)->put(route('holding.entities.update', $entity), $payload([$tier->id => 'C']))
            ->assertSessionHasErrors("custom_fields.{$tier->id}");
        $this->actingAs($owner)->put(route('holding.entities.update', $entity), $payload([
            $lei->id => ' 5299001ABC ', $tier->id => 'B', $audited->id => true, 999 => 'ignored',
        ]))->assertSessionHasNoErrors();
        $this->assertEquals([$lei->id => '5299001ABC', $tier->id => 'B', $audited->id => true], $entity->refresh()->custom_fields);

        $this->actingAs($owner)->get(route('holding.entities.show', $entity))->assertInertia(fn (Assert $page) => $page
            ->where('customFields.0.label', 'LEI')
            ->where('customFields.0.value', '5299001ABC')
            ->where('customFields.2.value', true));

        // Reorder, then remove a field together with its values.
        $this->actingAs($owner)->put(route('holding.fields.move', $audited), ['direction' => 'up'])->assertSessionHasNoErrors();
        $this->assertSame([$lei->id, $audited->id, $tier->id], EntityField::query()->ordered()->pluck('id')->all());
        $this->actingAs($owner)->delete(route('holding.fields.destroy', $tier))->assertSessionHasNoErrors();
        $this->assertEquals([$lei->id => '5299001ABC', $audited->id => true], $entity->refresh()->custom_fields);
    }

    public function test_only_holding_wide_managers_define_fields(): void
    {
        $entity = Entity::factory()->create();
        $manager = $this->userWith($entity, ['entities.view', 'entities.manage']);

        $this->actingAs($manager)->get(route('holding.fields.index'))->assertForbidden();
        $this->actingAs($manager)->post(route('holding.fields.store'), ['label' => 'X', 'type' => 'text'])->assertForbidden();
    }

    public function test_an_entity_with_documents_is_not_deleted_but_notes_go_with_it(): void
    {
        $entity = Entity::factory()->create();
        EntityNote::create(['entity_id' => $entity->id, 'body' => 'n']);
        $this->assertNull(app(DeleteEntity::class)->blocker($entity));

        $this->upload($this->owner(), $entity);
        $this->assertNotNull(app(DeleteEntity::class)->blocker($entity));
    }
}
