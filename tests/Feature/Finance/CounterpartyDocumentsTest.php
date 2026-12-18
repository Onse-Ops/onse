<?php

namespace Tests\Feature\Finance;

use App\Actions\Holding\DeleteEntity;
use App\Audit\ActivityRecord;
use App\Http\Middleware\DemoGuard;
use App\Models\Counterparty;
use App\Models\CounterpartyDocument;
use App\Models\Entity;
use App\Models\Role;
use App\Models\User;
use App\Notifications\CounterpartyDocumentExpiring;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CounterpartyDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private Entity $a;

    private Entity $b;

    private Counterparty $acme;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake((string) config('filesystems.documents'));
        $this->a = Entity::factory()->create(['name' => 'Alpha']);
        $this->b = Entity::factory()->create(['name' => 'Beta']);
        $this->acme = Counterparty::query()->create(['name' => 'Acme', 'kind' => 'vendor']);
    }

    /** @param list<string> $permissions */
    private function userWith(array $permissions, ?Entity $entity = null): User
    {
        $role = Role::create(['name' => 'r'.uniqid(), 'label' => 'r']);
        $role->syncPermissions($permissions);

        return User::factory()->withRole($role, $entity)->create();
    }

    private function upload(User $user, Entity $for, array $extra = []): TestResponse
    {
        return $this->actingAs($user)->post(route('finance.counterparties.documents.store', $this->acme), [
            'entity_id' => $for->id,
            'file' => UploadedFile::fake()->createWithContent('MSA Acme.pdf', '%PDF-1.4 secret terms'),
            ...$extra,
        ]);
    }

    public function test_finance_uploads_for_their_company_encrypted_and_audited(): void
    {
        $finance = $this->userWith(['finance.view', 'finance.post'], $this->a);

        $this->upload($finance, $this->a, ['type' => 'contract', 'expires_on' => '2030-01-01'])->assertSessionHasNoErrors();
        $doc = CounterpartyDocument::query()->sole();
        $this->assertSame($this->a->id, $doc->entity_id);
        $stored = Storage::disk((string) config('filesystems.documents'))->get($doc->path);
        $this->assertStringNotContainsString('secret terms', (string) $stored);
        $this->assertSame('%PDF-1.4 secret terms', Crypt::decryptString((string) $stored));

        $this->actingAs($finance)->get(route('finance.counterparties.documents.show', $doc))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'");

        $log = ActivityRecord::query()->where('event', 'document_uploaded')->sole();
        $this->assertSame('finance', $log->area);
        $this->assertSame($this->a->id, $log->entity_id);

        // Dropped without a type: "other", named after the file.
        $this->upload($finance, $this->a, ['batch' => 1])->assertSessionHasNoErrors();
        $this->assertSame('MSA Acme', CounterpartyDocument::query()->latest('id')->first()?->title);
    }

    public function test_files_follow_our_company(): void
    {
        $alpha = $this->userWith(['finance.view', 'finance.post'], $this->a);
        $beta = $this->userWith(['finance.view', 'finance.post'], $this->b);
        $this->upload($alpha, $this->a)->assertSessionHasNoErrors();
        $doc = CounterpartyDocument::query()->sole();

        // Beta can't file for Alpha, nor see, change or remove Alpha's files.
        $this->upload($beta, $this->a)->assertForbidden();
        $this->actingAs($beta)->get(route('finance.counterparties.show', $this->acme))
            ->assertInertia(fn (Assert $p) => $p->has('documents', 0)->where('companies', [['id' => $this->b->id, 'name' => 'Beta']]));
        $this->actingAs($beta)->get(route('finance.counterparties.documents.show', $doc))->assertForbidden();
        $this->actingAs($beta)->put(route('finance.counterparties.documents.update', $doc), ['type' => 'nda'])->assertForbidden();
        $this->actingAs($beta)->delete(route('finance.counterparties.documents.destroy', $doc))->assertForbidden();

        $this->actingAs($alpha)->get(route('finance.counterparties.show', $this->acme))
            ->assertInertia(fn (Assert $p) => $p->component('finance/counterparties/show')
                ->has('documents', 1)->where('documents.0.context', 'Alpha')->where('documents.0.canManage', true));
    }

    public function test_readers_read_and_agreement_managers_handle_files(): void
    {
        $poster = $this->userWith(['finance.view', 'finance.post'], $this->a);
        $this->upload($poster, $this->a)->assertSessionHasNoErrors();
        $doc = CounterpartyDocument::query()->sole();

        $reader = $this->userWith(['finance.view'], $this->a);
        $this->actingAs($reader)->get(route('finance.counterparties.documents.show', $doc))->assertOk();
        $this->actingAs($reader)->get(route('finance.counterparties.show', $this->acme))
            ->assertInertia(fn (Assert $p) => $p->where('documents.0.canManage', false)->where('companies', []));
        $this->upload($reader, $this->a)->assertForbidden();
        $this->actingAs($reader)->delete(route('finance.counterparties.documents.destroy', $doc))->assertForbidden();

        // Agreements managers, without finance, find counterparties and handle papers.
        $legal = $this->userWith(['agreements.manage'], $this->a);
        $this->acme->forceFill(['notes' => 'pays late', 'login' => 'ops@us'])->save();
        $this->actingAs($legal)->get(route('finance.counterparties.index'))->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('counterparties.data.0.notes', null)
                ->where('counterparties.data.0.login', null)->where('counterparties.data.0.linesCount', null));
        $this->actingAs($legal)->get(route('finance.counterparties.show', $this->acme))
            ->assertInertia(fn (Assert $p) => $p->has('documents', 1)->where('canEdit', false)->where('counterparty.notes', null));
        $this->actingAs($reader)->get(route('finance.counterparties.show', $this->acme))
            ->assertInertia(fn (Assert $p) => $p->where('counterparty.notes', 'pays late'));
        $this->upload($legal, $this->a, ['type' => 'nda'])->assertSessionHasNoErrors();
        $this->actingAs($legal)->put(route('finance.counterparties.documents.update', $doc), ['type' => 'contract', 'title' => 'MSA'])->assertSessionHasNoErrors();
        $this->actingAs($legal)->delete(route('finance.counterparties.documents.destroy', $doc))->assertSessionHasNoErrors();
        $this->assertSame(1, CounterpartyDocument::query()->count());

        // Neither: no way in.
        $nobody = $this->userWith(['people.view'], $this->a);
        $this->actingAs($nobody)->get(route('finance.counterparties.show', $this->acme))->assertForbidden();
        $this->actingAs($nobody)->get(route('finance.counterparties.index'))->assertForbidden();
    }

    public function test_reminders_reach_those_who_handle_the_company_once(): void
    {
        Notification::fake();
        $alpha = $this->userWith(['finance.view', 'finance.post'], $this->a);
        $beta = $this->userWith(['finance.view', 'finance.post'], $this->b);
        $reader = $this->userWith(['finance.view'], $this->a);
        $this->upload($alpha, $this->a, ['type' => 'contract', 'expires_on' => now()->addDays(10)->toDateString()]);

        $this->artisan('counterparties:document-reminders')->assertSuccessful();
        $this->artisan('counterparties:document-reminders')->assertSuccessful();

        Notification::assertSentToTimes($alpha, CounterpartyDocumentExpiring::class, 1);
        Notification::assertNotSentTo([$beta, $reader], CounterpartyDocumentExpiring::class);
    }

    public function test_no_files_for_a_liquidated_company_or_an_archived_counterparty(): void
    {
        $finance = $this->userWith(['finance.view', 'finance.post'], $this->a);
        $this->a->forceFill(['status' => 'liquidated'])->save();
        $this->upload($finance, $this->a)->assertSessionHasErrors('entity_id');
        $this->a->forceFill(['status' => 'active'])->save();
        $this->acme->forceFill(['archived_at' => now()])->save();
        $this->upload($finance, $this->a)->assertSessionHasErrors('file');
        $this->assertSame(0, CounterpartyDocument::query()->count());
    }

    public function test_our_company_with_contracts_cannot_be_deleted_and_demo_blocks_uploads(): void
    {
        $this->upload($this->userWith(['finance.view', 'finance.post'], $this->a), $this->a);
        $this->assertNotNull(app(DeleteEntity::class)->blocker($this->a));
        $this->assertContains('finance.counterparties.documents.store', DemoGuard::BLOCKED);
    }
}
