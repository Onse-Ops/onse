<?php

namespace App\Http\Controllers\Finance;

use App\Banking\BankInbox;
use App\Banking\BankRules;
use App\Banking\CategorySuggestions;
use App\Commitments\InboxPayment;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Models\BankImport;
use App\Models\BankImportRow;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\User;
use App\Support\CurrentEntity;
use App\Support\FinanceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CSV bank statements → inbox (finance.view to read, finance.post to import
 * and book, per entity of the money account).
 */
class BankImportController extends Controller
{
    public function __construct(private readonly BankInbox $inbox) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinanceView), 403);
        $status = in_array($request->query('status'), ['pending', 'booked', 'ignored', 'duplicate'], true) ? (string) $request->query('status') : 'pending';
        $current = CurrentEntity::get($request);
        $visible = Entity::query()->accessibleBy($user, Permission::FinanceView)->select('id');

        $rows = BankImportRow::query()->with(['moneyAccount:id,entity_id,name,currency_code', 'moneyAccount.entity:id,code', 'journalEntry:id,number', 'bankRule:id,text'])
            ->whereHas('moneyAccount', fn ($q) => $q->whereIn('entity_id', $visible)->when($current && $user->can(Permission::FinanceView->value, $current), fn ($w) => $w->where('entity_id', $current->id)))
            ->when($request->integer('account'), fn ($q, $id) => $q->where('money_account_id', $id))
            ->where('status', $status)
            ->orderByDesc('date')->orderByDesc('id')
            ->paginate(50)->withQueryString();

        $payments = InboxPayment::forLines('bank_import_row_id', $rows->pluck('id')->all());

        $bookable = $rows->getCollection()->filter(fn (BankImportRow $r) => $user->can(Permission::FinancePost->value, $r->moneyAccount->entity_id));
        $suggestions = app(CategorySuggestions::class)->for($bookable, $payments);

        $accounts = MoneyAccount::query()->active()->with('entity:id,code')->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::FinancePost)->select('id'))->orderBy('name')->get();
        $last = BankImport::query()->whereIn('money_account_id', $accounts->pluck('id'))
            // Lines sent by an assistant or the API have no columns to remember.
            ->whereNotNull('mapping->date')->latest('id')->get()->unique('money_account_id')->mapWithKeys(fn (BankImport $i) => [$i->money_account_id => $i->mapping]);

        return Inertia::render('finance/bank-inbox', [
            'rows' => $rows->through(fn (BankImportRow $r) => [
                'id' => $r->id,
                'date' => $r->date->toDateString(),
                'amount' => Money::str(Money::of($r->amount)),
                'currency' => $r->moneyAccount->currency_code,
                'account' => $r->moneyAccount->name,
                'accountId' => $r->money_account_id,
                'entityId' => $r->moneyAccount->entity_id,
                'entity' => $r->moneyAccount->entity->code,
                'description' => $r->description,
                'reference' => $r->reference,
                'counterparty' => $r->counterparty_name,
                'status' => $r->status,
                'payment' => $payments[$r->id] ?? null,
                'suggestion' => $suggestions[$r->id] ?? null,
                // What a rule made from it would look for.
                'ruleText' => CategorySuggestions::payee($r) ?? '',
                'byRule' => $r->bankRule?->text,
                'entry' => $r->journalEntry ? ['id' => $r->journalEntry->id, 'number' => $r->journalEntry->number] : null,
                'canBook' => $user->can(Permission::FinancePost->value, $r->moneyAccount->entity_id),
            ]),
            'status' => $status,
            'importAccounts' => $accounts->map(fn (MoneyAccount $m) => ['id' => $m->id, 'name' => $m->name, 'entity' => $m->entity->code, 'currency' => $m->currency_code, 'mapping' => $last[$m->id] ?? null])->values(),
            // Rows of an account whose entity has gone dormant still need booking.
            ...FinanceContext::formOptions($user, $accounts->pluck('entity_id')),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'money_account_id' => ['required', 'integer'],
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
            'mapping' => ['required', 'array'],
            'mapping.delimiter' => ['required', Rule::in([',', ';', "\t", '|'])],
            'mapping.has_header' => ['required', 'boolean'],
            'mapping.date' => ['required', 'integer', 'min:0', 'max:100'],
            'mapping.date_format' => ['required', Rule::in(['Y-m-d', 'd.m.Y', 'd/m/Y', 'm/d/Y', 'd-m-Y', 'Y/m/d'])],
            'mapping.amount' => ['nullable', 'integer', 'min:0', 'max:100'],
            'mapping.debit' => ['nullable', 'required_without:mapping.amount', 'integer', 'min:0', 'max:100'],
            'mapping.credit' => ['nullable', 'required_without:mapping.amount', 'integer', 'min:0', 'max:100'],
            'mapping.description' => ['nullable', 'integer', 'min:0', 'max:100'],
            'mapping.reference' => ['nullable', 'integer', 'min:0', 'max:100'],
            'mapping.counterparty' => ['nullable', 'integer', 'min:0', 'max:100'],
            'mapping.fee' => ['nullable', 'integer', 'min:0', 'max:100'],
            'mapping.decimal' => ['required', Rule::in(['.', ','])],
        ]);
        $account = MoneyAccount::query()->active()->whereKey($data['money_account_id'])->firstOrFail();
        Gate::authorize(Permission::FinancePost->value, $account->entity_id);

        $mapping = Arr::only($data['mapping'], ['delimiter', 'has_header', 'date', 'date_format', 'amount', 'debit', 'credit', 'description', 'reference', 'counterparty', 'fee', 'decimal']);
        $mapping['has_header'] = (bool) $mapping['has_header'];
        // Debit/credit columns win over a single amount column.
        if (filled($mapping['debit'] ?? null) || filled($mapping['credit'] ?? null)) {
            $mapping['amount'] = null;
        }

        $import = $this->call(fn () => $this->inbox->import($account, (string) file_get_contents((string) $request->file('file')->getRealPath()), (string) $request->file('file')->getClientOriginalName(), $mapping, $request->user()));
        Inertia::flash('toast', ['type' => 'success', 'message' => __(':n lines imported, :d already known.', ['n' => $import->rows_count, 'd' => $import->duplicates_count])]);

        return back();
    }

    public function book(Request $request, BankImportRow $row): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $row->moneyAccount->entity_id);
        $data = $request->validate([
            'kind' => ['sometimes', Rule::in(['cashflow', 'transfer'])],
            'category_id' => ['exclude_if:kind,transfer', 'required_without:splits', 'nullable', 'integer'],
            'splits' => ['exclude_if:kind,transfer', 'nullable', 'array', 'min:2', 'max:20'],
            'splits.*.category_id' => ['required', 'integer'],
            'splits.*.amount' => ['required', 'string', 'max:60'],
            'counterparty_id' => ['exclude_if:kind,transfer', 'nullable', 'integer', 'exists:counterparties,id'],
            'other_account_id' => ['exclude_unless:kind,transfer', 'required', 'integer'],
            'amount_other' => ['exclude_unless:kind,transfer', 'nullable', 'string', 'max:60'],
            'rate_other' => ['exclude_unless:kind,transfer', 'nullable', 'string', 'max:40'],
            'description' => ['nullable', 'string', 'max:255'],
            'rate' => ['nullable', 'string', 'max:40'],
            'post' => ['sometimes', 'boolean'],
            'confirm_duplicate' => ['sometimes', 'boolean'],
            // "Always like this": also a rule for the next ones.
            'rule' => ['exclude_if:kind,transfer', 'nullable', 'array'],
            'rule.text' => ['required_with:rule', 'string', 'max:120'],
            'rule.auto_post' => ['required_with:rule', 'boolean'],
        ]);
        /** @var User $user */
        $user = $request->user();
        $rule = $data['rule'] ?? null;
        if ($rule !== null && filled($data['splits'] ?? null)) {
            throw ValidationException::withMessages(['rule.text' => __('A rule gives one category: it cannot repeat a split.')]);
        }

        $this->call(fn () => DB::transaction(function () use ($row, $data, $rule, $user) {
            $this->inbox->book($row, Arr::except($data, 'rule'), $user, (bool) ($data['post'] ?? false));
            if ($rule !== null) {
                $saved = app(BankRules::class)->remember($row, (string) $rule['text'], (int) $data['category_id'], isset($data['counterparty_id']) ? (int) $data['counterparty_id'] : null, (bool) $rule['auto_post'], $user);
                Inertia::flash('toast', ['type' => 'success', 'message' => $saved->wasRecentlyCreated ? __('Rule saved.') : __('Your rule “:text” was changed.', ['text' => $saved->text])]);
            }
        }));

        return back();
    }

    /** Several lines at once, each with the category the person saw or chose. */
    public function bookMany(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:100'],
            'rows.*.id' => ['required', 'integer', 'distinct'],
            'rows.*.category_id' => ['required', 'integer'],
            'rows.*.counterparty_id' => ['nullable', 'integer', 'exists:counterparties,id'],
            'post' => ['sometimes', 'boolean'],
        ]);
        $choices = [];
        foreach ($data['rows'] as $r) {
            $choices[(int) $r['id']] = ['category_id' => (int) $r['category_id'], 'counterparty_id' => isset($r['counterparty_id']) ? (int) $r['counterparty_id'] : null];
        }
        $rows = BankImportRow::query()->with('moneyAccount')->whereKey(array_keys($choices))->get();
        abort_unless($rows->count() === count($choices), 404);
        foreach ($rows->map(fn (BankImportRow $r) => $r->moneyAccount->entity_id)->unique() as $entityId) {
            Gate::authorize(Permission::FinancePost->value, $entityId);
        }

        $result = $this->inbox->bookMany($choices, $request->user(), (bool) ($data['post'] ?? false));
        $left = count($result['failed']);
        Inertia::flash('toast', ['type' => $left === 0 ? 'success' : 'warning', 'message' => $left === 0
            ? __('Lines booked: :n.', ['n' => $result['booked']])
            : __('Lines booked: :n. Not booked: :left, see why next to them.', ['n' => $result['booked'], 'left' => $left])]);
        Inertia::flash('notBooked', (object) $result['failed']);

        return back();
    }

    public function link(Request $request, BankImportRow $row): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $row->moneyAccount->entity_id);
        $id = (int) $request->validate(['journal_entry_id' => ['required', 'integer']])['journal_entry_id'];
        $this->call(fn () => $this->inbox->link($row, $id, $request->user()));

        return back();
    }

    public function ignore(Request $request, BankImportRow $row): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $row->moneyAccount->entity_id);
        $this->call(fn () => $this->inbox->ignore($row, $request->user()));

        return back();
    }

    public function reopen(Request $request, BankImportRow $row): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $row->moneyAccount->entity_id);
        $this->call(fn () => $this->inbox->reopen($row, $request->user()));

        return back();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $call
     * @return T
     */
    private function call(callable $call): mixed
    {
        try {
            return $call();
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }
    }
}
