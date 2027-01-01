<?php

namespace Tests\Feature\Banking;

use App\Banking\BankInbox;
use App\Banking\BankRules;
use App\Banking\BankText;
use App\Enums\InvoiceKind;
use App\Enums\JournalType;
use App\Enums\SystemRole;
use App\Jobs\ApplyBankRulesJob;
use App\Ledger\Categories;
use App\Ledger\EntryChanges;
use App\Ledger\Ledger;
use App\Ledger\LineInput;
use App\Ledger\Operations\RecordCashflow;
use App\Models\BankImportRow;
use App\Models\BankRule;
use App\Models\Counterparty;
use App\Models\Engagement;
use App\Models\Entity;
use App\Models\ExpectedPayment;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\MoneyAccount;
use App\Models\PayrollLine;
use App\Models\PayrollPayment;
use App\Models\PayrollRun;
use App\Models\Person;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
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

    /** @return string the line's status after the rules ran */
    private function one(string $amount, string $text, ?string $reference = 'X', string $date = '2026-01-15'): string
    {
        return app(BankInbox::class)->importLines($this->bank, [['date' => $date, 'amount' => $amount, 'description' => $text, 'reference' => $reference, 'counterparty' => null]], 's', [], $this->finance)->rows()->sole()->status;
    }

    private function vendor(string $name): Counterparty
    {
        return Counterparty::query()->create(['name' => $name, 'kind' => 'vendor']);
    }

    public function test_the_same_payment_from_another_statement_waits(): void
    {
        $this->rule('figma');
        $this->assertSame('booked', $this->one('-20', 'FIGMA', 'REF-1'));
        $this->assertSame('pending', $this->one('-20', 'FIGMA card', null)); // another feed, no reference
        $this->assertSame('pending', $this->one('-20', 'FIGMA', 'REF-1', '2026-01-16')); // value date
        $this->assertSame('booked', $this->one('-20.01', 'FIGMA', 'REF-2'));
        $this->assertSame('booked', $this->one('-20', 'FIGMA', 'REF-3', '2026-02-15')); // next month
        // Twice in one statement is two payments.
        $this->import([['-7', 'FIGMA a'], ['-7', 'FIGMA b']], date: '2026-03-10');
        $this->assertSame(['booked', 'booked'], [$this->row('FIGMA a')->status, $this->row('FIGMA b')->status]);
    }

    public function test_a_draft_of_the_payment_waits_for_a_person(): void
    {
        $vendor = $this->vendor('Google Ireland');
        $draft = fn (string $amount, ?int $counterparty) => app(RecordCashflow::class)->handle(JournalType::Expense, ['entity_id' => $this->a->id, 'date' => '2026-01-05', 'money_account_id' => $this->bank->id, 'category_id' => $this->account($this->a, '6400')->id, 'amount' => $amount, 'counterparty_id' => $counterparty, 'description' => 'due'], $this->finance, false);
        $draft('100', $vendor->id);
        $this->rule('gsuite', counterparty: $vendor->id);
        $this->rule('hetzner');

        $this->assertSame('pending', $this->one('-100', 'PAYPAL GSUITE', '1', '2026-01-15')); // ten days late
        $this->assertSame('pending', $this->one('-131', 'PAYPAL GSUITE', '2', '2026-01-05')); // another amount, same vendor
        $this->assertSame('pending', $this->one('-100.50', 'HETZNER', '3', '2026-01-06')); // about the amount
        $this->assertSame('booked', $this->one('-131', 'PAYPAL GSUITE', '4', '2026-02-05')); // too late to be it
        $this->assertSame('booked', $this->one('-50', 'HETZNER', '5', '2026-01-06'));
    }

    public function test_a_bill_is_recognised_without_the_rule_naming_its_vendor(): void
    {
        $this->rate('USD', '0.9', '2026-01-15');
        $bill = fn (string $name, array $over) => Invoice::query()->forceCreate([
            'entity_id' => $this->a->id, 'kind' => InvoiceKind::Purchase, 'type' => 'invoice', 'status' => 'issued', 'counterparty_id' => $this->vendor($name)->id,
            'currency_code' => 'EUR', 'issue_date' => '2026-01-10', 'subtotal' => '500', 'tax_total' => '0', 'total' => '500', 'paid_total' => '0', ...$over,
        ]);
        $bill('Figma Inc', []);
        $bill('Zoom Video', ['status' => 'draft', 'total' => '80']);
        $bill('Someone Else', ['currency_code' => 'USD', 'total' => '300']);
        foreach (['figma', 'adobe', 'hetzner'] as $text) {
            $this->rule($text);
        }

        $this->assertSame('pending', $this->one('-120', 'FIGMA part payment', '1')); // named, another amount
        $this->assertSame('pending', $this->one('-80', 'ADOBE', '2')); // a bill still in draft
        $this->assertSame('pending', $this->one('-275', 'HETZNER', '3')); // 300 USD is 270
        $this->assertSame('booked', $this->one('-120.10', 'HETZNER', '4'));
    }

    public function test_an_invoice_to_a_company_of_the_group_is_recognised(): void
    {
        $b = $this->entity('BETA');
        $b->update(['name' => 'Beta Studio']);
        Invoice::query()->forceCreate(['entity_id' => $this->a->id, 'kind' => InvoiceKind::Sales, 'type' => 'invoice', 'status' => 'issued', 'partner_entity_id' => $b->id, 'currency_code' => 'EUR', 'issue_date' => '2026-01-10', 'subtotal' => '10000', 'tax_total' => '0', 'total' => '10000', 'paid_total' => '0']);
        $this->rule('beta', '4100', direction: 'in');
        $this->assertSame('pending', $this->one('4000', 'BETA part'));
    }

    public function test_a_transfer_between_own_accounts_waits(): void
    {
        $other = $this->moneyAccount($this->a, name: 'Revolut');
        $this->rule('revolut');
        $this->import([['1000', 'Top up']], $other, '2026-01-14');
        $this->assertSame('pending', $this->one('-1000', 'REVOLUT TOP UP', '1'));
        $this->assertSame('booked', $this->one('-9', 'REVOLUT FEE', '2'));

        // The first half was booked before the second was there to see: the second waits.
        $this->assertSame('booked', $this->one('-700', 'REVOLUT', '3'));
        $this->rule('topup', '4100', direction: 'in');
        $this->import([['700', 'TOPUP Main']], $other, '2026-01-16');
        $this->assertSame('pending', $this->row('TOPUP Main')->status);
    }

    public function test_an_entry_with_several_bank_lines_counts_as_one(): void
    {
        $this->rule('hosting');
        $line = fn (string $code, string $side, string $amount) => new LineInput($this->account($this->a, $code), $side === 'debit', 'EUR', BigDecimal::of($amount), BigDecimal::one());
        $bank = fn (string $amount) => new LineInput($this->bank->glAccount, false, 'EUR', BigDecimal::of($amount), BigDecimal::one());
        $ledger = app(Ledger::class);
        $ledger->post($ledger->createDraft($this->a, CarbonImmutable::parse('2026-01-14'), 'two', JournalType::Manual, [$line('6400', 'debit', '102'), $bank('100'), $bank('2')], $this->finance, []), $this->finance);
        $this->assertSame('pending', $this->one('-102', 'HOSTING', '1'));
        $this->assertSame('booked', $this->one('-100', 'HOSTING', '2'));
    }

    public function test_what_a_person_ignored_is_not_booked_from_another_feed(): void
    {
        $this->import([['-20', 'FIGMA private']]);
        app(BankInbox::class)->ignore($this->row('FIGMA private'), $this->finance);
        $this->rule('figma');
        $this->assertSame('pending', $this->one('-20', 'FIGMA', null));
    }

    public function test_salaries_are_left_to_payroll(): void
    {
        $person = Person::factory()->create(['legal_name' => 'Jane Doe', 'preferred_name' => null]);
        $engagement = Engagement::query()->create(['person_id' => $person->id, 'entity_id' => $this->a->id, 'type' => 'employment', 'title' => 'Dev', 'start_date' => '2026-01-01']);
        $engagement->compensations()->create(['amount' => '3000', 'currency_code' => 'EUR', 'period' => 'monthly', 'effective_from' => '2026-01-01']);
        $this->rule('jane', '6100');
        $this->rule('wages');
        $this->rule('taxoffice', '6200');
        $this->actingAs($this->owner());
        $this->post(route('payroll.store'), ['entity_id' => $this->a->id, 'month' => '2026-01'])->assertSessionHasNoErrors();
        $run = PayrollRun::query()->sole();
        $this->post(route('payroll.submit', $run))->assertSessionHasNoErrors();
        $this->post(route('payroll.approve', $run))->assertSessionHasNoErrors();

        $second = PayrollLine::query()->sole()->replicate();
        $second->forceFill(['person_id' => Person::factory()->create()->id, 'engagement_id' => null, 'compensation_id' => null, 'base' => '4000', 'computed_base' => '4000'])->save();
        $this->assertSame('pending', $this->one('-7000', 'WAGES for everyone', '0'));
        $this->assertSame('pending', $this->one('-310', 'TAXOFFICE', '00')); // the run booked that cost
        $this->assertSame('pending', $this->one('-1000', 'DOE JANE advance', '1'));
        $this->assertSame('pending', $this->one('-3000', 'WAGES', '2'));
        $this->assertSame('booked', $this->one('-40', 'WAGES lunch', '3'));

        // Paid too much: it comes back from her, it is no income.
        $entry = JournalEntry::query()->latest('id')->firstOrFail();
        PayrollPayment::query()->forceCreate(['payroll_run_id' => $run->id, 'journal_entry_id' => $entry->id, 'money_account_id' => $this->bank->id, 'date' => '2026-01-14', 'overpaid' => '500', 'overpaid_functional' => '500', 'overpaid_person_id' => $person->id]);
        $this->rule('jane', '4100', direction: 'in');
        $this->rule('refundable', '4100', direction: 'in');
        $this->assertSame('pending', $this->one('200', 'JANE DOE', '4'));
        $this->assertSame('pending', $this->one('500', 'REFUNDABLE', '5'));
        $this->assertSame('booked', $this->one('300', 'REFUNDABLE', '6'));
    }

    public function test_the_importer_must_still_be_allowed_when_the_job_runs(): void
    {
        $this->rule('figma');
        Queue::fake();
        $this->import([['-20', 'FIGMA late']]);
        $job = Queue::pushed(ApplyBankRulesJob::class)->sole();
        $this->finance->forceFill(['is_active' => false])->save();
        $job->handle(app(BankRules::class));
        $this->assertSame('pending', $this->row('FIGMA late')->status);

        $this->finance->forceFill(['is_active' => true])->save();
        $job->handle(app(BankRules::class));
        $this->assertSame('booked', $this->row('FIGMA late')->status);
    }

    public function test_a_long_statement_is_worked_through_in_parts(): void
    {
        $this->rule('figma');
        $this->import([...array_fill(0, BankRules::CHUNK, ['-1', 'Coffee']), ['-20', 'FIGMA last']]);
        $this->assertSame('booked', $this->row('FIGMA last')->status);
    }

    public function test_a_queue_that_is_down_does_not_fail_the_import(): void
    {
        $this->rule('figma');
        Bus::shouldReceive('dispatch')->andThrow(new RuntimeException('redis is down'));
        $this->assertSame('pending', $this->one('-20', 'FIGMA'));
    }

    public function test_an_archived_counterparty_waits_for_a_person(): void
    {
        $vendor = $this->vendor('Old');
        $this->rule('figma', counterparty: $vendor->id);
        $vendor->forceFill(['archived_at' => now()])->save();
        $this->assertSame('pending', $this->one('-20', 'FIGMA'));
    }

    public function test_a_line_that_pays_a_commitment_keeps_its_category(): void
    {
        $vendor = $this->vendor('Landlord');
        $this->travelTo('2026-01-10 09:00');
        $this->actingAs($this->owner())->post(route('finance.commitments.store'), [
            'entity_id' => $this->a->id, 'type' => 'expense', 'description' => 'Office', 'money_account_id' => $this->bank->id, 'category_id' => $this->account($this->a, '6500')->id,
            'counterparty_id' => $vendor->id, 'amount' => '100', 'every_months' => 1, 'next_date' => '2026-01-15', 'payment_method' => 'card', 'creates_drafts' => false, 'responsible_ids' => [$this->finance->id],
        ])->assertSessionHasNoErrors();
        $this->travelTo('2026-01-16 09:00');
        $rule = $this->rule('landlord', '6400');
        $this->assertSame('pending', $this->one('-100', 'LANDLORD rent', '1'));
        $this->assertNotNull(ExpectedPayment::query()->where('bank_import_row_id', $this->row('LANDLORD rent')->id)->first());

        // When both say the same, the rule books it and the payment stays made.
        $rule->delete();
        $this->rule('landlord', '6500', counterparty: $vendor->id);
        ExpectedPayment::query()->update(['bank_import_row_id' => null, 'status' => 'open', 'manual_only' => false]);
        BankImportRow::query()->delete();
        $this->assertSame('booked', $this->one('-100', 'LANDLORD rent 2', '2'));
        $this->assertSame(['paid', $this->row('LANDLORD rent 2')->id], array_values(ExpectedPayment::query()->toBase()->orderBy('due_on')->first(['status', 'bank_import_row_id']) |> get_object_vars(...)));
    }

    public function test_what_may_book_by_itself(): void
    {
        $data = ['entity_id' => $this->a->id, 'direction' => 'out', 'text' => 'Owner', 'category_id' => $this->account($this->a, '3300')->id, 'counterparty_id' => null, 'auto_post' => true];
        $this->post(route('finance.bank-rules.store'), $data)->assertSessionHasErrors('auto_post');
        $this->post(route('finance.bank-rules.store'), [...$data, 'auto_post' => false])->assertSessionHasNoErrors();
        $cost = [...$data, 'category_id' => $this->account($this->a, '6400')->id];
        $this->post(route('finance.bank-rules.store'), [...$cost, 'text' => 'Card payment 123'])->assertSessionHasErrors('text');
        $this->post(route('finance.bank-rules.store'), [...$cost, 'text' => 'car'])->assertSessionHasErrors('text'); // begins CARD
        $this->post(route('finance.bank-rules.store'), [...$cost, 'text' => 'Card payment', 'auto_post' => false])->assertSessionHasNoErrors();

        // A rule stays in its company: lines it booked name it there.
        $b = $this->entity('BETA');
        $rule = $this->rule('figma');
        $this->actingAs($this->owner())->put(route('finance.bank-rules.update', $rule), [...$cost, 'entity_id' => $b->id, 'category_id' => $this->account($b, '6400')->id])->assertSessionHasErrors('entity_id');
        $this->assertSame($this->a->id, $rule->refresh()->entity_id);
    }

    public function test_booking_again_keeps_the_rule_as_it_is_shown(): void
    {
        $this->rule('figma', auto: true);
        Queue::fake();
        $this->import([['-20', 'FIGMA x']]);
        $this->assertTrue($this->suggestion('FIGMA x')['ruleAuto']);
        $this->post(route('finance.bank-inbox.book', $this->row('FIGMA x')), ['category_id' => $this->account($this->a, '6500')->id, 'rule' => ['text' => 'figma', 'auto_post' => true]])
            ->assertInertiaFlash('toast.message', 'Your rule “figma” was changed.');
    }
}
