<?php

namespace Tests\Feature\Banking;

use App\Banking\BankInbox;
use App\Banking\BankRules;
use App\Banking\BankText;
use App\Enums\InvoiceKind;
use App\Enums\JournalType;
use App\Enums\SystemRole;
use App\Ledger\Categories;
use App\Ledger\EntryChanges;
use App\Ledger\Operations\RecordCashflow;
use App\Models\BankImportRow;
use App\Models\BankRule;
use App\Models\Counterparty;
use App\Models\Entity;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Finance\LedgerTestCase;

class BankRulesTest extends LedgerTestCase
{
    private Entity $a;

    private MoneyAccount $bank;

    private User $finance;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->entity('ALPHA');
        $this->bank = $this->moneyAccount($this->a, name: 'Main');
        $this->finance = $this->userWithRole(SystemRole::Finance, $this->a);
        $this->actingAs($this->finance);
    }

    /** @param list<array{string, string}> $lines amount, text */
    private function import(array $lines, ?MoneyAccount $account = null, string $date = '2026-01-15', ?User $user = null): void
    {
        static $n = 0;
        app(BankInbox::class)->importLines($account ?? $this->bank, array_map(function (array $l) use (&$n, $date) {
            return ['date' => $date, 'amount' => $l[0], 'description' => $l[1], 'reference' => 'R'.++$n, 'counterparty' => null];
        }, $lines), 's', [], $user ?? $this->finance);
    }

    private function row(string $text): BankImportRow
    {
        return BankImportRow::query()->where('description', $text)->latest('id')->firstOrFail();
    }

    private function rule(string $text, string $code = '6400', bool $auto = true, string $direction = 'out', ?int $counterparty = null, ?Entity $entity = null): BankRule
    {
        $entity ??= $this->a;

        return app(BankRules::class)->save($entity->id, ['direction' => $direction, 'text' => $text, 'category_id' => $this->account($entity, $code)->id, 'counterparty_id' => $counterparty, 'auto_post' => $auto], $this->finance);
    }

    /** @return array<string, mixed>|null */
    private function suggestion(string $text): ?array
    {
        return collect($this->get(route('finance.bank-inbox.index'))->inertiaProps('rows.data'))->firstWhere('description', $text)['suggestion'];
    }

    /** @return array<string, array{string, string, bool}> */
    public static function texts(): array
    {
        return [
            'a word' => ['figma', 'CARD 44 FIGMA REF 12', true],
            'glued to a code' => ['spotify', 'SPOTIFYP1234 STOCKHOLM', true],
            'after a star' => ['Spotify', 'PAYPAL *SPOTIFY', true],
            'not inside a word' => ['uber', 'TUBERCULOSIS FUND', false],
            'every word, in any order' => ['marketplace amazon', 'AMAZON 123 MARKETPLACE', true],
            'one word is missing' => ['amazon marketplace', 'AMAZON PRIME', false],
            'a short word is whole' => ['al market', 'ALDI MARKET', false],
            'cyrillic' => ['Сільпо', 'Оплата карткою СІЛЬПО 17', true],
        ];
    }

    #[DataProvider('texts')]
    public function test_which_lines_have_the_words(string $rule, string $line, bool $fits): void
    {
        $this->assertSame($fits, BankText::has(new BankImportRow(['description' => $line, 'amount' => '-1']), BankText::key($rule)));
    }

    public function test_a_rule_suggests_and_goes_before_habit(): void
    {
        $vendor = Counterparty::query()->create(['name' => 'Figma Inc', 'kind' => 'vendor']);
        $this->import([['-10', 'FIGMA 1'], ['-20', 'FIGMA 2'], ['30', 'FIGMA 3']]);
        $this->post(route('finance.bank-inbox.book', $this->row('FIGMA 1')), ['category_id' => $this->account($this->a, '6500')->id])->assertSessionHasNoErrors();
        $this->assertNull($this->suggestion('FIGMA 2')['rule']);

        $rule = $this->rule('Figma', auto: false, counterparty: $vendor->id);
        $s = $this->suggestion('FIGMA 2');
        $this->assertSame([$rule->category_id, $vendor->id, 'Figma'], [$s['categoryId'], $s['counterpartyId'], $s['rule']]);
        // Money in is another direction: the rule says nothing about it.
        $this->assertNull($this->suggestion('FIGMA 3')['rule'] ?? null);

        // It only suggests: a new import is not booked.
        $this->import([['-40', 'FIGMA 4']]);
        $this->assertSame('pending', $this->row('FIGMA 4')->status);
    }

    public function test_an_automatic_rule_posts_new_lines_only(): void
    {
        $this->import([['-10', 'FIGMA old']]);
        $rule = $this->rule('figma');
        $this->import([['-20', 'FIGMA new'], ['-5', 'Coffee'], ['7', 'FIGMA back']]);

        $row = $this->row('FIGMA new');
        $this->assertSame(['booked', $rule->id, $this->finance->id], [$row->status, $row->bank_rule_id, $row->resolved_by]);
        $this->assertTrue($row->journalEntry->isPosted());
        $this->assertSame($rule->category_id, $row->journalEntry->meta['category_id']);
        foreach (['FIGMA old', 'Coffee', 'FIGMA back'] as $waiting) {
            $this->assertSame('pending', $this->row($waiting)->status, $waiting);
        }
        $this->assertSame('figma', collect($this->get(route('finance.bank-inbox.index', ['status' => 'booked']))->inertiaProps('rows.data'))->sole()['byRule']);

        // Sent back by a person, it stays with them.
        app(EntryChanges::class)->reverse($row->journalEntry, null, $this->finance, 'wrong');
        $this->import([['-1', 'Other']]);
        $this->assertSame(['pending', null], [$row->refresh()->status, $row->bank_rule_id]);
    }

    public function test_the_rule_that_says_most_decides(): void
    {
        $this->rule('amazon');
        $this->rule('amazon web services', '6500', auto: false);
        $this->import([['-20', 'AMAZON MARKET'], ['-30', 'AMAZON WEB SERVICES']]);
        $this->assertSame('booked', $this->row('AMAZON MARKET')->status);
        // The better one only suggests, so the general one doesn't book it either.
        $this->assertSame('pending', $this->row('AMAZON WEB SERVICES')->status);
        $this->assertSame('amazon web services', $this->suggestion('AMAZON WEB SERVICES')['rule']);
    }

    public function test_it_never_books_what_may_be_known_already(): void
    {
        $this->rule('figma');
        // A duplicate of an earlier import.
        $line = [['date' => '2026-01-15', 'amount' => '-20', 'description' => 'FIGMA twice', 'reference' => 'SAME', 'counterparty' => null]];
        app(BankInbox::class)->importLines($this->bank, $line, 's', [], $this->finance);
        app(BankInbox::class)->importLines($this->bank, $line, 's', [], $this->finance);
        $this->assertSame(['booked', 'duplicate'], BankImportRow::query()->orderBy('id')->pluck('status')->all());

        // Recorded by hand two days earlier.
        app(RecordCashflow::class)->handle(JournalType::Expense, ['entity_id' => $this->a->id, 'date' => '2026-01-13', 'money_account_id' => $this->bank->id, 'category_id' => $this->account($this->a, '6400')->id, 'amount' => '55', 'description' => 'by hand'], $this->finance, true);
        $this->import([['-55', 'FIGMA known'], ['-56', 'FIGMA other']]);
        $this->assertSame(['pending', 'booked'], [$this->row('FIGMA known')->status, $this->row('FIGMA other')->status]);
    }

    public function test_it_leaves_payments_of_open_invoices(): void
    {
        $vendor = Counterparty::query()->create(['name' => 'Figma Inc', 'kind' => 'vendor']);
        $this->rule('figma', counterparty: $vendor->id);
        $this->rule('adobe');
        $bill = fn (?int $counterparty, string $total) => Invoice::query()->forceCreate([
            'entity_id' => $this->a->id, 'kind' => InvoiceKind::Purchase, 'type' => 'invoice', 'status' => 'issued', 'counterparty_id' => $counterparty,
            'currency_code' => 'EUR', 'issue_date' => '2026-01-10', 'subtotal' => $total, 'tax_total' => '0', 'total' => $total, 'paid_total' => '0',
        ]);
        $open = $bill($vendor->id, '500');
        $bill(Counterparty::query()->create(['name' => 'Someone', 'kind' => 'vendor'])->id, '77');

        $this->import([['-20', 'FIGMA part'], ['-77', 'ADOBE same amount'], ['-78', 'ADOBE other']]);
        $this->assertSame(['pending', 'pending', 'booked'], [$this->row('FIGMA part')->status, $this->row('ADOBE same amount')->status, $this->row('ADOBE other')->status]);

        $open->forceFill(['paid_total' => '500', 'status' => 'paid'])->save();
        $this->import([['-21', 'FIGMA after']]);
        $this->assertSame('booked', $this->row('FIGMA after')->status);
    }

    public function test_above_the_approval_limit_it_leaves_a_draft(): void
    {
        $this->a->update(['expense_approval_threshold' => '100']);
        $this->rule('figma');
        $this->import([['-500', 'FIGMA big'], ['-50', 'FIGMA small']]);
        $this->assertFalse($this->row('FIGMA big')->journalEntry->isPosted());
        $this->assertTrue($this->row('FIGMA small')->journalEntry->isPosted());
    }

    public function test_a_line_that_cannot_be_booked_stays(): void
    {
        $this->rule('figma');
        $this->import([['-10', 'FIGMA usd']], $this->moneyAccount($this->a, 'USD', name: 'USD')); // no rate
        $this->assertSame('pending', $this->row('FIGMA usd')->status);
    }

    public function test_always_like_this_while_booking(): void
    {
        $this->import([['-10', 'CARD 44 FIGMA REF 12'], ['-11', 'FIGMA next']]);
        $this->assertSame('figma', collect($this->get(route('finance.bank-inbox.index'))->inertiaProps('rows.data'))->firstWhere('description', 'CARD 44 FIGMA REF 12')['ruleText']);
        $row = $this->row('CARD 44 FIGMA REF 12');
        $book = fn (array $data) => $this->post(route('finance.bank-inbox.book', $row), ['category_id' => $this->account($this->a, '6400')->id, 'post' => true, ...$data]);

        // Refused as a whole: the line isn't booked without its rule.
        $book(['rule' => ['text' => 'adobe', 'auto_post' => false]])->assertSessionHasErrors('rule.text');
        $book(['rule' => ['text' => '44', 'auto_post' => false]])->assertSessionHasErrors('rule.text');
        $part = ['category_id' => $this->account($this->a, '6400')->id, 'amount' => '5'];
        $book(['splits' => [$part, $part], 'rule' => ['text' => 'figma', 'auto_post' => false]])->assertSessionHasErrors('rule.text');
        $this->assertSame('pending', $row->refresh()->status);
        $this->assertSame(0, BankRule::query()->count());

        $book(['rule' => ['text' => 'figma', 'auto_post' => false]])->assertSessionHasNoErrors();
        $rule = BankRule::query()->sole();
        $this->assertSame(['out', false, $this->a->id], [$rule->direction, $rule->auto_post, $rule->entity_id]);
        $this->assertNull($row->refresh()->bank_rule_id);
        $this->assertSame('figma', $this->suggestion('FIGMA next')['rule']);

        // The same words again change the rule.
        $this->post(route('finance.bank-inbox.book', $this->row('FIGMA next')), ['category_id' => $this->account($this->a, '6500')->id, 'rule' => ['text' => 'FIGMA', 'auto_post' => true]])->assertSessionHasNoErrors();
        $this->assertSame([$this->account($this->a, '6500')->id, true], [$rule->refresh()->category_id, $rule->auto_post]);
        $this->assertSame(1, BankRule::query()->count());
    }

    public function test_the_rules_page(): void
    {
        $data = ['entity_id' => $this->a->id, 'direction' => 'out', 'text' => 'Figma', 'category_id' => $this->account($this->a, '6400')->id, 'counterparty_id' => null, 'auto_post' => false];
        $this->post(route('finance.bank-rules.store'), $data)->assertSessionHasNoErrors();
        $rule = BankRule::query()->sole();
        $this->assertSame('Figma', $this->get(route('finance.bank-rules.index'))->assertOk()->inertiaProps('rules.0.text'));

        $this->post(route('finance.bank-rules.store'), [...$data, 'text' => 'FIGMA!'])->assertSessionHasErrors('text');
        $this->post(route('finance.bank-rules.store'), [...$data, 'text' => '- a 1'])->assertSessionHasErrors('text');
        $this->post(route('finance.bank-rules.store'), [...$data, 'text' => 'x income', 'category_id' => $this->account($this->a, '4100')->id])->assertSessionHasErrors('category_id');
        $this->post(route('finance.bank-rules.store'), [...$data, 'text' => 'other books', 'category_id' => $this->account($this->entity('BETA'), '6400')->id])->assertSessionHasErrors('category_id');
        // Money in may be a refund of a cost.
        $this->post(route('finance.bank-rules.store'), [...$data, 'direction' => 'in'])->assertSessionHasNoErrors();

        $this->put(route('finance.bank-rules.update', $rule), [...$data, 'text' => 'Figma Inc', 'auto_post' => true])->assertSessionHasNoErrors();
        $this->assertSame(['Figma Inc', true], [$rule->refresh()->text, $rule->auto_post]);
        $this->delete(route('finance.bank-rules.destroy', $rule))->assertSessionHasNoErrors();
        $this->assertSame(1, BankRule::query()->count());
    }

    public function test_only_who_may_post_in_the_company(): void
    {
        $b = $this->entity('BETA');
        $theirs = $this->rule('figma', entity: $b);
        $data = ['entity_id' => $b->id, 'direction' => 'out', 'text' => 'mine', 'category_id' => $this->account($b, '6400')->id, 'auto_post' => true];
        $this->post(route('finance.bank-rules.store'), $data)->assertForbidden();
        $this->put(route('finance.bank-rules.update', $theirs), [...$data, 'entity_id' => $this->a->id])->assertForbidden();
        $this->delete(route('finance.bank-rules.destroy', $theirs))->assertForbidden();
        $this->assertSame([], $this->get(route('finance.bank-rules.index'))->inertiaProps('rules'));
        // Nor moved into books one can't post in.
        $ours = $this->rule('ours');
        $this->put(route('finance.bank-rules.update', $ours), $data)->assertForbidden();

        $this->actingAs($this->userWithRole(SystemRole::Auditor))->get(route('finance.bank-rules.index'))->assertForbidden();
        $this->post(route('finance.bank-rules.store'), [...$data, 'entity_id' => $this->a->id])->assertForbidden();

        // A rule of one company says nothing in another.
        $this->import([['-10', 'FIGMA here']]);
        $this->assertSame('pending', $this->row('FIGMA here')->status);
    }

    public function test_a_category_of_a_rule_cannot_be_turned_off(): void
    {
        $this->rule('figma', auto: false);
        $this->expectExceptionMessage('rules: 1');
        Categories::assertUnused($this->account($this->a, '6400'));
    }

    public function test_a_rolled_back_import_books_nothing(): void
    {
        $this->rule('figma');
        DB::beginTransaction();
        $this->import([['-10', 'FIGMA dry run']]);
        DB::rollBack();
        $this->assertSame(0, BankImportRow::query()->count());
        $this->assertSame(0, JournalEntry::query()->count());
    }
}
