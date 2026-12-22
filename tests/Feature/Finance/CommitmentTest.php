<?php

namespace Tests\Feature\Finance;

use App\Audit\ActivityRecord;
use App\Ledger\Fx\FetchExchangeRates;
use App\Models\Commitment;
use App\Models\Counterparty;
use App\Models\CounterpartyDocument;
use App\Models\Currency;
use App\Models\Entity;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\PaymentCard;
use App\Models\RecurringTemplate;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/** Commitments (subscriptions, rent, retainers) and the cards they are charged to. */
class CommitmentTest extends LedgerTestCase
{
    private Entity $hold;

    private MoneyAccount $bank;

    private Counterparty $google;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-06-15 09:00'));
        $this->hold = $this->entity();
        $this->bank = $this->moneyAccount($this->hold);
        $this->google = Counterparty::query()->create(['name' => 'Google', 'kind' => 'vendor']);
        $this->owner = $this->owner();
        $this->actingAs($this->owner);
    }

    /** @return array<string, mixed> */
    private function payload(array $over = []): array
    {
        return [
            'entity_id' => $this->hold->id, 'type' => 'expense', 'description' => 'Google Workspace', 'counterparty_id' => $this->google->id,
            'money_account_id' => $this->bank->id, 'category_id' => $this->account($this->hold, '6400')->id, 'amount' => '120',
            'every_months' => 1, 'next_date' => '2026-07-01', 'payment_method' => 'direct_debit', 'responsible_ids' => [$this->owner->id], ...$over,
        ];
    }

    private function commitment(array $over = []): Commitment
    {
        $this->post(route('finance.commitments.store'), $this->payload($over))->assertSessionHasNoErrors();

        return Commitment::query()->latest('id')->firstOrFail();
    }

    private function card(array $over = []): PaymentCard
    {
        $this->post(route('finance.cards.store'), [
            'entity_id' => $this->hold->id, 'label' => 'Visa', 'last4' => '4242', 'exp_month' => 2, 'exp_year' => 2028, 'money_account_id' => $this->bank->id, ...$over,
        ])->assertSessionHasNoErrors();

        return PaymentCard::query()->latest('id')->firstOrFail();
    }

    private function userWith(array $permissions, ?Entity $entity = null): User
    {
        $role = Role::create(['name' => 'r'.uniqid(), 'label' => 'r']);
        $role->syncPermissions($permissions);

        return User::factory()->withRole($role, $entity)->create();
    }

    public function test_recurring_templates_become_commitments_and_keep_drafting(): void
    {
        $migration = require database_path('migrations/2027_01_02_100000_turn_recurring_templates_into_commitments.php');
        $migration->down();
        $id = DB::table('recurring_templates')->insertGetId([
            'entity_id' => $this->hold->id, 'type' => 'expense', 'money_account_id' => $this->bank->id, 'category_id' => $this->account($this->hold, '6500')->id,
            'amount' => '900', 'description' => 'Office rent', 'every_months' => 1, 'next_date' => '2026-06-10', 'anchor_date' => '2026-01-10', 'occurrences' => 5,
            'is_active' => true, 'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $migration->up();

        $rent = Commitment::query()->findOrFail($id);
        $this->assertTrue($rent->creates_drafts);
        $this->assertSame('EUR', $rent->currency_code);
        $this->assertSame(3, $rent->grace_days);
        $this->assertNull($rent->payment_method, 'nobody said how it is paid');
        $this->assertSame([$this->owner->id], $rent->responsibles()->pluck('users.id')->all());

        $this->artisan('commitments:run')->assertSuccessful();
        $this->assertSame('2026-06-10', JournalEntry::query()->sole()->date->toDateString());
        $this->assertSame('2026-07-10', $rent->fresh()->next_date->toDateString());
        $this->get('/finance/recurring')->assertRedirect('/finance/commitments');
    }

    public function test_undoing_the_change_does_not_start_drafting_what_did_not(): void
    {
        $quiet = $this->commitment();
        $drafting = $this->commitment(['creates_drafts' => true]);
        $migration = require database_path('migrations/2027_01_02_100000_turn_recurring_templates_into_commitments.php');
        $migration->down();
        $this->assertFalse((bool) DB::table('recurring_templates')->where('id', $quiet->id)->value('is_active'));
        $this->assertTrue((bool) DB::table('recurring_templates')->where('id', $drafting->id)->value('is_active'));
        $migration->up();
    }

    public function test_drafts_go_on_when_someone_takes_over_from_an_author_who_left(): void
    {
        $author = $this->userWith(['finance.view', 'finance.post'], $this->hold);
        $this->actingAs($author);
        $c = $this->commitment(['next_date' => '2026-06-15', 'creates_drafts' => true]);
        // Another's edit leaves the author as they are, as long as they can post.
        $this->actingAs($this->owner)->put(route('finance.commitments.update', $c), $this->payload(['next_date' => '2026-06-15', 'creates_drafts' => true, 'amount' => '130']))->assertSessionHasNoErrors();
        $this->assertSame($author->id, $c->fresh()->created_by);

        $author->forceFill(['is_active' => false])->save();
        $this->artisan('commitments:run')->assertSuccessful();
        $this->assertSame(0, JournalEntry::query()->count());

        $this->put(route('finance.commitments.update', $c), $this->payload(['next_date' => '2026-06-15', 'creates_drafts' => true]))->assertSessionHasNoErrors();
        $this->artisan('commitments:run')->assertSuccessful();
        $this->assertSame($this->owner->id, JournalEntry::query()->sole()->created_by);
    }

    public function test_rates_go_on_for_a_currency_only_a_commitment_uses(): void
    {
        $this->commitment(['currency_code' => 'GBP']);
        $this->put(route('finance.settings.update'), ['reporting_currency' => 'EUR', 'active_currencies' => ['USD']])->assertSessionHasNoErrors();
        $this->assertTrue((bool) Currency::query()->where('code', 'GBP')->value('is_active'));

        Currency::query()->where('code', 'GBP')->update(['is_active' => false]);
        $this->assertContains('GBP', FetchExchangeRates::wantedCurrencies()->pluck('code')->all());
    }

    public function test_activity_written_about_recurring_templates_still_opens(): void
    {
        $c = $this->commitment();
        activity('finance')->causedBy($this->owner)->performedOn(RecurringTemplate::query()->findOrFail($c->id))->event('updated')->log('updated');
        $this->assertTrue(ActivityRecord::query()->where('subject_type', RecurringTemplate::class)->exists());

        $this->get(route('activity.index'))->assertOk();
        // Its history has the lines from before the change, and its name.
        $history = route('activity.index', ['subject' => "Commitment:{$c->id}"]);
        $this->get($history)->assertInertia(fn (Assert $p) => $p->where('subjectLabel', 'Google Workspace')
            ->has('activities.data', 2)->where('activities.data.0.subject.type', 'RecurringTemplate'));
        $this->actingAs(User::factory()->create())->get($history)->assertInertia(fn (Assert $p) => $p->where('subjectLabel', null)->has('activities.data', 0));
    }

    public function test_a_change_of_who_looks_after_it_is_logged(): void
    {
        $c = $this->commitment();
        $colleague = User::factory()->create(['name' => 'Olha']);
        $logged = fn () => ActivityRecord::query()->where('event', 'responsibles_changed');
        $this->put(route('finance.commitments.update', $c), $this->payload())->assertSessionHasNoErrors();
        $this->assertSame(0, $logged()->count());

        $this->put(route('finance.commitments.update', $c), $this->payload(['responsible_ids' => [$colleague->id]]))->assertSessionHasNoErrors();
        $line = $logged()->sole();
        $this->assertSame(['old' => [$this->owner->name], 'new' => ['Olha']], $line->properties?->toArray());
        $this->assertSame($this->hold->id, $line->entity_id);
        $this->assertSame('finance', $line->area);
    }

    public function test_a_commitment_is_saved_with_how_it_is_paid_and_who_looks_after_it(): void
    {
        $colleague = User::factory()->create(['name' => 'Olha']);
        $card = $this->card();
        $this->assertSame('2028-02-29', $card->expires_on->toDateString());

        $c = $this->commitment([
            'payment_method' => 'card', 'payment_card_id' => $card->id, 'amount_min' => '100', 'amount_max' => '150', 'grace_days' => 1,
            'renews_on' => '2027-03-01', 'notice_days' => 30, 'auto_renew' => true, 'responsible_ids' => [$this->owner->id, $colleague->id],
        ]);
        $this->assertSame('2027-01-30', $c->cancelBy()?->toDateString());
        $this->assertFalse($c->creates_drafts);

        $this->get(route('finance.commitments.index'))->assertInertia(fn (Assert $p) => $p->component('finance/commitments/index')
            ->where('rows.0.card.name', 'Visa ·· 4242')->where('rows.0.cancelBy', '2027-01-30')->has('rows.0.responsibles', 2)
            ->where('monthly.expense', '120'));
        $this->get(route('finance.commitments.edit', $c))->assertInertia(fn (Assert $p) => $p->component('finance/commitments/form')
            ->where('commitment.payment_card_id', $card->id)->has('cards', 1));

        // Paid another way: the card goes; without a renewal date so does the notice.
        $this->put(route('finance.commitments.update', $c), $this->payload(['payment_card_id' => $card->id, 'notice_days' => 30, 'auto_renew' => true]))->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertNull($c->payment_card_id);
        $this->assertNull($c->notice_days);
        $this->assertFalse($c->auto_renew);
        $this->assertSame([$this->owner->id], $c->responsibles()->pluck('users.id')->all());
    }

    public function test_what_it_points_at_must_belong_together(): void
    {
        $other = $this->entity('OTHER');
        $foreignCard = $this->card(['entity_id' => $other->id, 'money_account_id' => null]);
        $acme = Counterparty::query()->create(['name' => 'Acme', 'kind' => 'vendor']);
        $document = fn (Entity $e, Counterparty $c) => CounterpartyDocument::query()->create(['counterparty_id' => $c->id, 'entity_id' => $e->id, 'type' => 'contract', 'path' => 'x', 'original_name' => 'x.pdf', 'mime' => 'application/pdf', 'size' => 1]);
        $store = fn (array $over) => $this->post(route('finance.commitments.store'), $this->payload($over));

        $store(['payment_method' => 'card', 'payment_card_id' => $foreignCard->id])->assertSessionHasErrors('payment_card_id');
        $store(['counterparty_document_id' => $document($this->hold, $acme)->id])->assertSessionHasErrors('counterparty_document_id');
        $store(['counterparty_document_id' => $document($other, $this->google)->id])->assertSessionHasErrors('counterparty_document_id');
        $store(['amount_min' => '130', 'amount_max' => '150'])->assertSessionHasErrors('amount_min');
        $store(['amount_min' => '100'])->assertSessionHasErrors('amount_max');
        $store(['responsible_ids' => []])->assertSessionHasErrors('responsible_ids');
        $store(['responsible_ids' => [User::factory()->create(['is_active' => false])->id]])->assertSessionHasErrors('responsible_ids');
        $store(['payment_method' => null])->assertSessionHasErrors('payment_method');
        // A draft is booked in the account's currency.
        $store(['currency_code' => 'USD', 'creates_drafts' => true])->assertSessionHasErrors('creates_drafts');
        $this->assertSame(0, Commitment::query()->count());

        $contract = $document($this->hold, $this->google);
        $this->assertSame($contract->id, $this->commitment(['counterparty_document_id' => $contract->id])->counterparty_document_id);
    }

    public function test_without_drafts_the_date_moves_on_the_day_after(): void
    {
        $c = $this->commitment(['next_date' => '2026-06-15']);
        $this->artisan('commitments:run')->assertSuccessful();
        $this->assertSame('2026-06-15', $c->fresh()->next_date->toDateString(), 'due today is still next');

        $this->travelTo(CarbonImmutable::parse('2026-06-16 06:30'));
        $this->artisan('commitments:run')->assertSuccessful();
        $this->assertSame('2026-07-15', $c->fresh()->next_date->toDateString());
        $this->assertSame(0, JournalEntry::query()->count());
    }

    public function test_monthly_total_converts_and_names_missing_rates(): void
    {
        $this->rate('USD', '0.5', '2026-06-14');
        $this->commitment(['every_months' => 12, 'amount' => '1200', 'currency_code' => 'USD']); // 100 USD = 50 EUR a month
        $this->commitment(['amount' => '10', 'currency_code' => 'GBP']);
        $this->commitment(['amount' => '30']);
        $this->commitment(['amount' => '999', 'is_active' => false]);
        $this->commitment(['type' => 'income', 'amount' => '300', 'every_months' => 3, 'category_id' => $this->account($this->hold, '4200')->id]);

        $this->get(route('finance.counterparties.show', $this->google))->assertInertia(fn (Assert $p) => $p
            ->has('services.rows', 5)
            ->where('services.monthly', ['currency' => 'EUR', 'expense' => '80', 'income' => '100', 'missingRates' => ['GBP']]));
    }

    public function test_access_follows_the_paying_company(): void
    {
        $other = $this->entity('OTHER');
        $c = $this->commitment();
        $card = $this->card();
        $reader = $this->userWith(['finance.view'], $this->hold);
        $stranger = $this->userWith(['finance.view', 'finance.post'], $other);

        $this->actingAs($reader)->get(route('finance.commitments.index'))->assertInertia(fn (Assert $p) => $p->has('rows', 1)->where('rows.0.canManage', false)->where('canCreate', false));
        $this->actingAs($reader)->get(route('finance.commitments.edit', $c))->assertForbidden();
        $this->actingAs($reader)->put(route('finance.cards.archive', $card), ['archived' => true])->assertForbidden();

        $this->actingAs($stranger)->get(route('finance.commitments.index'))->assertInertia(fn (Assert $p) => $p->has('rows', 0));
        $this->actingAs($stranger)->get(route('finance.cards.index'))->assertInertia(fn (Assert $p) => $p->has('cards', 0));
        $this->actingAs($stranger)->post(route('finance.commitments.store'), $this->payload())->assertForbidden();
        $this->actingAs($stranger)->delete(route('finance.commitments.destroy', $c))->assertForbidden();
        $this->actingAs($stranger)->put(route('finance.cards.update', $card), ['label' => 'x', 'last4' => '1111', 'exp_month' => 1, 'exp_year' => 2030])->assertForbidden();
        $this->actingAs($this->userWith(['agreements.manage']))->get(route('finance.counterparties.show', $this->google))->assertInertia(fn (Assert $p) => $p->where('services', null));
    }

    public function test_cards_keep_four_digits_and_stay_while_used(): void
    {
        $store = fn (array $over) => $this->post(route('finance.cards.store'), ['entity_id' => $this->hold->id, 'label' => 'Visa', 'last4' => '4242', 'exp_month' => 7, 'exp_year' => 2026, ...$over]);
        $store(['last4' => '4242424242424242'])->assertSessionHasErrors('last4');
        foreach (['Visa 4242 4242 4242 4242', '4242.4242.4242.4242', "4242\u{00A0}4242\u{00A0}4242\u{00A0}4242"] as $label) {
            $store(['label' => $label])->assertSessionHasErrors('label');
        }
        $store(['money_account_id' => $this->moneyAccount($this->entity('OTHER'))->id])->assertSessionHasErrors('money_account_id');

        $card = $this->card(['exp_month' => 7, 'exp_year' => 2026]);
        $c = $this->commitment(['payment_method' => 'card', 'payment_card_id' => $card->id, 'next_date' => '2026-08-01']);
        $this->get(route('finance.cards.index'))->assertInertia(fn (Assert $p) => $p->where('cards.0.commitments', ['Google Workspace'])->where('cards.0.expiresInDays', 46));
        $this->get(route('finance.commitments.index'))->assertInertia(fn (Assert $p) => $p->where('rows.0.card.expiresBeforeNext', true));

        $this->delete(route('finance.cards.destroy', $card))->assertSessionHasErrors('card');
        // Archived: its commitment keeps it, new ones can't take it.
        $this->put(route('finance.cards.archive', $card), ['archived' => true])->assertSessionHasNoErrors();
        $this->put(route('finance.commitments.update', $c), $this->payload(['payment_method' => 'card', 'payment_card_id' => $card->id]))->assertSessionHasNoErrors();
        $store2 = $this->post(route('finance.commitments.store'), $this->payload(['payment_method' => 'card', 'payment_card_id' => $card->id]));
        $store2->assertSessionHasErrors('payment_card_id');

        $c->delete();
        $this->delete(route('finance.cards.destroy', $card))->assertSessionHasNoErrors();
        $this->assertModelMissing($card);
    }
}
