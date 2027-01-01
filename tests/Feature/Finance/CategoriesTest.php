<?php

namespace Tests\Feature\Finance;

use App\Enums\SystemRole;
use App\Models\Commitment;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\PnlLine;
use App\Models\Role;
use App\Models\User;
use App\Models\WalletRule;
use App\Support\FinanceContext;
use Illuminate\Support\Facades\DB;

/** Income and spending categories without the chart of accounts (finance.categories). */
class CategoriesTest extends LedgerTestCase
{
    private Entity $home;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->home = $this->entity('HOME');
        $this->editor = $this->userWith('finance.view', 'finance.categories');
    }

    private function userWith(string ...$permissions): User
    {
        $role = Role::create(['name' => 'r'.Role::query()->count(), 'label' => 'R']);
        $role->syncPermissions(array_values($permissions));

        return User::factory()->withRole($role)->create();
    }

    private function line(string $code): int
    {
        return (int) PnlLine::query()->where('code', $code)->valueOrFail('id');
    }

    /** @return array<string, mixed> */
    private function input(array $over = []): array
    {
        return ['entity_id' => $this->home->id, 'name' => 'Pets', 'group_id' => $this->account($this->home, '6000')->id, 'pnl_line_id' => $this->line('office'), ...$over];
    }

    public function test_a_new_category_gets_a_code_and_can_be_booked_at_once(): void
    {
        $this->actingAs($this->editor)->post(route('finance.categories.store'), $this->input())->assertSessionHasNoErrors();

        $pets = GlAccount::query()->where('name', 'Pets')->sole();
        $this->assertSame(['6001', 'expense', $this->line('office'), true, true, null], [$pets->code, $pets->type->value, $pets->pnl_line_id, $pets->is_postable, $pets->is_active, $pets->system_key]);
        $this->assertSame($this->account($this->home, '6000')->id, $pets->parent_id);

        // An income group makes it income: the type is never typed in.
        $this->post(route('finance.categories.store'), $this->input(['name' => 'Benefits', 'group_id' => $this->account($this->home, '4000')->id, 'pnl_line_id' => $this->line('revenue')]))->assertSessionHasNoErrors();
        $this->assertSame('revenue', GlAccount::query()->where('name', 'Benefits')->sole()->type->value);

        $offered = collect(FinanceContext::formOptions($this->owner())['expenseCategories'])->pluck('id');
        $this->assertContains($pets->id, $offered);
    }

    public function test_the_page_lists_categories_only(): void
    {
        $bank = $this->moneyAccount($this->home);
        $page = $this->actingAs($this->editor)->get(route('finance.categories.index'))->assertOk()->inertiaProps();

        $ids = array_column($page['categories'], 'id');
        $this->assertContains($this->account($this->home, '6500')->id, $ids);
        foreach ([$bank->gl_account_id, $this->account($this->home, '2100')->id, $this->account($this->home, '6000')->id] as $other) {
            $this->assertNotContains($other, $ids);
        }
        $rows = collect($page['categories'])->keyBy('name');
        $this->assertSame(['income', 'Revenue', $this->line('revenue'), true], [$rows['Sales revenue']['kind'], $rows['Sales revenue']['group'], $rows['Sales revenue']['lineId'], $rows['Sales revenue']['canTurnOff']]);
        $this->assertFalse($rows['Salaries and wages']['canTurnOff']);
        $this->assertTrue($page['canManage']);
        $this->assertNotContains('EBITDA', array_column($page['lines'], 'label'), 'a subtotal holds no categories');
    }

    public function test_rename_move_and_turn_off(): void
    {
        $rent = $this->account($this->home, '6500');
        $sub = GlAccount::query()->create(['entity_id' => $this->home->id, 'parent_id' => $rent->id, 'code' => '6501', 'name' => 'Garage', 'type' => 'expense', 'pnl_line_id' => $rent->pnl_line_id]);
        $update = fn (GlAccount $a, array $over) => $this->actingAs($this->editor)->put(route('finance.categories.update', $a), ['name' => $a->name, 'pnl_line_id' => $a->pnl_line_id, 'active' => true, ...$over]);

        $update($rent, ['name' => 'Rent', 'pnl_line_id' => $this->line('travel'), 'active' => false])->assertSessionHasNoErrors();
        $this->assertSame(['Rent', $this->line('travel'), false, '6500'], [$rent->refresh()->name, $rent->pnl_line_id, $rent->is_active, $rent->code]);
        $this->assertSame($this->line('travel'), $sub->refresh()->pnl_line_id, 'it follows its parent');
        $this->assertNotContains($rent->id, array_column(FinanceContext::formOptions($this->owner())['expenseCategories'], 'id'));
        $this->assertSame(1, DB::table('activity_log')->where('subject_type', $rent->getMorphClass())->where('subject_id', $rent->id)->where('causer_id', $this->editor->id)->where('area', 'finance')
            ->where('attribute_changes', 'like', '%"Rent"%')->count());

        // The engine books here: the name may change, it stays on.
        $salaries = $this->account($this->home, '6100');
        $update($salaries, ['name' => 'Wages', 'active' => false])->assertSessionHasNoErrors();
        $this->assertSame(['Wages', true], [$salaries->refresh()->name, $salaries->is_active]);
    }

    public function test_one_that_something_books_to_cannot_be_turned_off(): void
    {
        $rent = $this->account($this->home, '6500');
        $commitment = Commitment::query()->create(['entity_id' => $this->home->id, 'type' => 'expense', 'description' => 'Flat', 'money_account_id' => $this->moneyAccount($this->home)->id, 'category_id' => $rent->id, 'amount' => '5', 'currency_code' => 'EUR', 'every_months' => 1, 'anchor_date' => '2026-01-01', 'next_date' => '2026-01-01', 'is_active' => true]);
        $rule = WalletRule::query()->create(['entity_id' => $this->home->id, 'name' => 'R', 'action' => 'expense', 'category_id' => $rent->id, 'is_active' => true]);
        $off = fn () => $this->actingAs($this->editor)->put(route('finance.categories.update', $rent), ['name' => 'Rent', 'pnl_line_id' => $rent->pnl_line_id, 'active' => false]);
        $message = fn (int $c, int $r) => ['active' => "It is still in use (commitments: {$c}, wallet rules: {$r}). Give them another category first."];

        $off()->assertSessionHasErrors($message(1, 1));
        $this->assertSame(['Office and rent', true], [$rent->refresh()->name, $rent->is_active], 'nothing is half saved');
        // Nor in the chart; everything else about it can change.
        $this->actingAs($this->owner())->put(route('finance.chart.update', $rent), ['name' => 'Rent', 'is_active' => false])->assertSessionHasErrors($message(1, 1));
        $this->put(route('finance.chart.update', $rent), ['name' => 'Rent', 'is_active' => true])->assertSessionHasNoErrors();

        $commitment->forceFill(['is_active' => false])->save();
        $off()->assertSessionHasErrors($message(0, 1));
        $rule->delete();
        $off()->assertSessionHasNoErrors();
        $this->assertFalse($rent->refresh()->is_active);
        // Already off: it can still be renamed when something old points to it.
        $commitment->forceFill(['is_active' => true])->save();
        $off()->assertSessionHasNoErrors();
    }

    public function test_codes_under_a_group_someone_named_themselves(): void
    {
        $group = fn (string $code) => GlAccount::query()->create(['entity_id' => $this->home->id, 'code' => $code, 'name' => "G {$code}", 'type' => 'expense', 'is_postable' => false]);
        foreach (['OPEX' => ['OPEX-1', 'OPEX-2'], '0100' => ['0100-1', '0100-2'], '9000' => ['9001', '9002'], str_repeat('9', 32) => [str_repeat('9', 26).'-1', str_repeat('9', 26).'-2']] as $code => $expected) {
            $g = $group((string) $code);
            foreach ($expected as $i => $want) {
                $this->actingAs($this->editor)->post(route('finance.categories.store'), $this->input(['name' => "{$code}/{$i}", 'group_id' => $g->id]))->assertSessionHasNoErrors();
                $this->assertSame($want, GlAccount::query()->where('name', "{$code}/{$i}")->sole()->code);
            }
        }
    }

    public function test_one_that_counts_with_its_parent_keeps_following_it(): void
    {
        $rent = $this->account($this->home, '6500');
        $sub = GlAccount::query()->create(['entity_id' => $this->home->id, 'parent_id' => $rent->id, 'code' => '6501', 'name' => 'Garage', 'type' => 'expense']);
        $save = fn (int $line) => $this->actingAs($this->editor)->put(route('finance.categories.update', $sub), ['name' => 'Parking', 'pnl_line_id' => $line, 'active' => true])->assertSessionHasNoErrors();

        $save($rent->pnl_line_id);
        $this->assertSame(['Parking', null], [$sub->refresh()->name, $sub->pnl_line_id]);
        $save($this->line('travel'));
        $this->assertSame($this->line('travel'), $sub->refresh()->pnl_line_id);
    }

    public function test_only_categories_of_a_company_one_may_edit(): void
    {
        $other = $this->entity('OTHER');
        $count = GlAccount::query()->count();
        $role = Role::create(['name' => 'local', 'label' => 'Local']);
        $role->syncPermissions(['finance.view', 'finance.categories']);
        $local = User::factory()->withRole($role, $this->home)->create();
        $body = ['name' => 'X', 'pnl_line_id' => $this->line('office'), 'active' => true];

        // Recording money, or the accountant's rights alone, don't include it.
        foreach ([$this->userWith('finance.view', 'finance.post'), $this->userWith('finance.view', 'finance.journal_manual')] as $user) {
            $this->actingAs($user)->post(route('finance.categories.store'), $this->input())->assertForbidden();
            $this->put(route('finance.categories.update', $this->account($this->home, '6500')), $body)->assertForbidden();
            $this->assertFalse($this->get(route('finance.categories.index'))->assertOk()->inertiaProps()['canManage']);
        }
        $this->actingAs($local)->post(route('finance.categories.store'), $this->input(['entity_id' => $other->id, 'group_id' => $this->account($other, '6000')->id]))->assertForbidden();
        $this->put(route('finance.categories.update', $this->account($other, '6500')), $body)->assertForbidden();
        $this->get(route('finance.categories.index', ['entity' => $other->id]))->assertForbidden();
        $this->actingAs($this->userWith('finance.categories'))->get(route('finance.categories.index'))->assertForbidden();

        // A group of another company, a balance-sheet group and a plain category are no groups here.
        foreach ([$this->account($other, '6000'), $this->account($this->home, '2000'), $this->account($this->home, '6500')] as $group) {
            $this->actingAs($this->editor)->post(route('finance.categories.store'), $this->input(['group_id' => $group->id]))->assertSessionHasErrors('group_id');
        }
        foreach (['6000', '2550', '3150', '1100'] as $code) {
            $this->put(route('finance.categories.update', $this->account($this->home, $code)), $body)->assertNotFound();
        }
        $this->post(route('finance.categories.store'), $this->input(['pnl_line_id' => $this->line('ebitda')]))->assertSessionHasErrors('pnl_line_id');
        $this->post(route('finance.categories.store'), $this->input(['name' => '']))->assertSessionHasErrors('name');
        $this->assertSame($count, GlAccount::query()->count());
        $this->assertSame(0, GlAccount::query()->where('name', 'X')->count());
    }

    public function test_it_does_not_open_the_chart_of_accounts(): void
    {
        $this->actingAs($this->editor)->post(route('finance.chart.store'), ['entity_id' => $this->home->id, 'code' => '2777', 'name' => 'Hidden debt', 'type' => 'liability', 'is_postable' => true])->assertForbidden();
        $this->put(route('finance.chart.update', $this->account($this->home, '6500')), ['name' => 'X', 'is_active' => true, 'is_intercompany' => true])->assertForbidden();
        $this->get(route('finance.transactions.create', 'manual'))->assertForbidden();
        // Choosing the report line is part of it, wherever it is done.
        $this->put(route('pnl.accounts.map', $this->account($this->home, '6500')), ['pnl_line_id' => $this->line('travel')])->assertSessionHasNoErrors();
        $this->assertSame($this->line('travel'), $this->account($this->home, '6500')->pnl_line_id);
    }

    public function test_the_migration_gives_it_to_every_role_that_had_it_and_no_other(): void
    {
        $custom = Role::create(['name' => 'bookkeeper', 'label' => 'Bookkeeper']);
        $custom->syncPermissions(['finance.view', 'finance.journal_manual']);
        $poster = Role::create(['name' => 'poster', 'label' => 'Poster']);
        $poster->syncPermissions(['finance.view', 'finance.post']);
        $finance = $this->userWithRole(SystemRole::Finance)->roleAssignments()->firstOrFail()->role;
        $this->assertContains('finance.categories', $finance->permissions(), 'new installs seed it');
        DB::table('role_permissions')->where('role_id', $finance->id)->where('permission', 'finance.categories')->delete();
        $before = [$custom->permissions(), $poster->permissions(), $finance->permissions()];

        $migration = require database_path('migrations/2027_01_09_100000_split_categories_from_manual_journals.php');
        $migration->up();
        $migration->up();

        $with = fn (array $p) => collect([...$p, 'finance.categories'])->sort()->values()->all();
        $this->assertSame([$with($before[0]), $before[1], $with($before[2])], [$custom->permissions(), $poster->permissions(), $finance->permissions()]);

        $migration->down();
        $this->assertSame($before[0], $custom->permissions());
    }
}
