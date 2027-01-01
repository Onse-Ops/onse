<?php

namespace App\Http\Controllers\Finance;

use App\Enums\AccountType;
use App\Enums\InvoiceKind;
use App\Enums\InvoiceStatus;
use App\Enums\Permission;
use App\Enums\TaxKind;
use App\Http\Controllers\Controller;
use App\Invoicing\InvoiceDocument;
use App\Invoicing\Invoices;
use App\Invoicing\Numbering;
use App\Invoicing\TaxPresets;
use App\Ledger\LedgerException;
use App\Ledger\Money;
use App\Models\BankImportRow;
use App\Models\Counterparty;
use App\Models\Currency;
use App\Models\Entity;
use App\Models\GlAccount;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoicePayment;
use App\Models\MoneyAccount;
use App\Models\TaxRate;
use App\Models\User;
use App\Models\Wallet;
use App\Modules\Module;
use App\Modules\Modules;
use App\Notifications\InvoiceSent;
use App\Support\CurrentEntity;
use App\Support\Like;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Sales invoices and purchase bills (docs/invoicing.md). Reading needs
 * finance.view in the company; writing finance.post (in both companies for an
 * intercompany invoice). Everything is written through App\Invoicing\Invoices.
 */
class InvoiceController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinanceView), 403);

        // /finance/bills lists purchase bills; /finance/invoices sales invoices.
        $kind = InvoiceKind::tryFrom((string) ($request->route('kind') ?? $request->query('kind', 'sales'))) ?? InvoiceKind::Sales;
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('search', ''));
        $current = CurrentEntity::get($request);
        $visible = Entity::query()->accessibleBy($user, Permission::FinanceView)->select('id');
        $today = CarbonImmutable::today();

        $base = Invoice::query()->where('kind', $kind)->whereIn('entity_id', $visible)
            ->when($current && $user->can(Permission::FinanceView->value, $current), fn ($q) => $q->where('entity_id', $current->id));

        $invoices = (clone $base)
            ->with(['entity:id,code', 'counterparty:id,name', 'partnerEntity:id,code,name,legal_name'])
            ->when($status === 'open', fn ($q) => $q->where('status', InvoiceStatus::Issued)->where('type', 'invoice'))
            ->when($status === 'overdue', fn ($q) => $q->where('status', InvoiceStatus::Issued)->where('type', 'invoice')->whereDate('due_date', '<', $today->toDateString()))
            ->when(in_array($status, ['draft', 'paid', 'cancelled'], true), fn ($q) => $q->where('status', $status))
            ->when($search !== '', fn ($q) => $q->where(function ($w) use ($search) {
                Like::orWhereContains($w, 'number', $search);
                Like::orWhereContains($w, 'reference', $search);
                $w->orWhereHas('counterparty', fn ($c) => Like::orWhereContains($c, 'name', $search));
            }))
            ->orderByRaw("case when status = 'draft' then 0 else 1 end")->orderByDesc('issue_date')->orderByDesc('id')
            ->paginate(50)->withQueryString()
            ->through(fn (Invoice $i) => [
                'id' => $i->id,
                'number' => $i->number,
                'type' => $i->type,
                'status' => $i->status->value,
                'overdue' => $i->isOverdue($today),
                'entity' => $i->entity->code,
                'partner' => $i->partnerName(),
                'intercompany' => $i->partner_entity_id !== null,
                'reference' => $i->reference,
                'issueDate' => $i->issue_date->toDateString(),
                'dueDate' => $i->due_date?->toDateString(),
                'currency' => $i->currency_code,
                'total' => Money::str(Money::of($i->total)),
                'due' => $i->due(),
            ]);

        // What is still open, per currency (amounts in different currencies are not added up).
        $open = (clone $base)->where('status', InvoiceStatus::Issued)->where('type', 'invoice')->get(['currency_code', 'total', 'paid_total', 'due_date']);
        $summary = $open->groupBy('currency_code')->map(fn ($rows, string $currency) => [
            'currency' => $currency,
            'open' => Money::str($rows->reduce(fn (BigDecimal $c, Invoice $i) => $c->plus(Money::of($i->total))->minus(Money::of($i->paid_total)), BigDecimal::zero())),
            'overdue' => Money::str($rows->filter(fn (Invoice $i) => $i->due_date !== null && $i->due_date->lt($today))
                ->reduce(fn (BigDecimal $c, Invoice $i) => $c->plus(Money::of($i->total))->minus(Money::of($i->paid_total)), BigDecimal::zero())),
            'count' => $rows->count(),
        ])->sortByDesc('count')->values();

        return Inertia::render('finance/invoices/index', [
            'kind' => $kind->value,
            'invoices' => $invoices,
            'summary' => $summary,
            'filters' => ['status' => $status, 'search' => $search],
            'canCreate' => $user->access()->canAnywhere(Permission::FinancePost),
        ]);
    }

    public function create(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinancePost), 403);
        $kind = InvoiceKind::tryFrom((string) $request->query('kind', 'sales')) ?? InvoiceKind::Sales;

        return Inertia::render('finance/invoices/form', [
            'invoice' => null,
            'kind' => $kind->value,
            'navTab' => self::navTab($kind),
            'defaults' => ['entityId' => CurrentEntity::id($request), 'date' => CarbonImmutable::today()->toDateString()],
            ...$this->formOptions($user),
        ]);
    }

    public function store(Request $request, Invoices $invoices): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $data = $this->validated($request);
        $entity = Entity::query()->findOrFail((int) $data['entity_id']);
        Gate::authorize(Permission::FinancePost->value, $entity);

        try {
            $invoice = $invoices->saveDraft($data, $user);
            if ($request->boolean('issue')) {
                $this->authorizeWrite($user, $invoice);
                $invoice = $invoices->issue($invoice, $user);
            }
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $invoice->isDraft() ? __('Draft saved.') : __('Issued as :number.', ['number' => $invoice->number])]);

        return to_route('finance.invoices.show', $invoice);
    }

    public function show(Request $request, Invoice $invoice): Response
    {
        /** @var User $user */
        $user = $request->user();
        Gate::authorize(Permission::FinanceView->value, $invoice->entity_id);
        $invoice->load(['entity', 'counterparty', 'partnerEntity', 'lines.account', 'payments.moneyAccount', 'creditNotes', 'creditOf', 'mirror.entity']);

        $canWrite = $this->canWrite($user, $invoice);
        $open = $invoice->status === InvoiceStatus::Issued && ! $invoice->isCreditNote();
        $intercompany = $invoice->partner_entity_id !== null;
        $sellerSide = $invoice->kind === InvoiceKind::Sales;

        return Inertia::render('finance/invoices/show', [
            'navTab' => self::navTab($invoice->kind),
            'invoice' => [
                'id' => $invoice->id,
                'kind' => $invoice->kind->value,
                'type' => $invoice->type,
                'status' => $invoice->status->value,
                'overdue' => $invoice->isOverdue(),
                'number' => $invoice->number,
                'entity' => ['id' => $invoice->entity->id, 'code' => $invoice->entity->code, 'currency' => $invoice->entity->functional_currency],
                'partner' => $invoice->partnerName(),
                'partnerEmail' => $invoice->counterparty?->email,
                'intercompany' => $intercompany,
                'currency' => $invoice->currency_code,
                'total' => Money::str(Money::of($invoice->total)),
                'paid' => Money::str(Money::of($invoice->paid_total)),
                'due' => $invoice->due(),
                'journalEntryId' => $invoice->journal_entry_id,
                'sentAt' => $invoice->sent_at?->toIso8601String(),
                'creditNotes' => $invoice->creditNotes->map(fn (Invoice $c) => ['id' => $c->id, 'number' => $c->number])->values(),
                'creditOf' => $invoice->creditOf ? ['id' => $invoice->creditOf->id, 'number' => $invoice->creditOf->number] : null,
                'mirror' => $invoice->mirror && $user->can(Permission::FinanceView->value, $invoice->mirror->entity_id)
                    ? ['id' => $invoice->mirror->id, 'number' => $invoice->mirror->number, 'entity' => $invoice->mirror->entity->code] : null,
                'payments' => $invoice->payments->map(fn (InvoicePayment $p) => [
                    'id' => $p->id,
                    'date' => $p->date->toDateString(),
                    'amount' => Money::str(Money::of($p->amount)),
                    'received' => Money::str(Money::of($p->received)),
                    'account' => $p->moneyAccount->name,
                    'accountCurrency' => $p->moneyAccount->currency_code,
                    'journalEntryId' => $p->journal_entry_id,
                ])->values(),
            ],
            'document' => InvoiceDocument::data($invoice),
            'can' => [
                'edit' => $canWrite && $invoice->isDraft(),
                'issue' => $canWrite && $invoice->isDraft(),
                'delete' => $canWrite && $invoice->isDraft(),
                // An intercompany bill is paid and cancelled from the seller's invoice.
                'pay' => $canWrite && $open && ($sellerSide || ! $intercompany),
                'cancel' => $canWrite && $open && Money::of($invoice->paid_total)->isZero() && ($sellerSide || ! $intercompany),
                'send' => $canWrite && ! $invoice->isDraft() && $sellerSide && ! $intercompany,
            ],
            'payment' => $canWrite && $open ? $this->paymentOptions($invoice) : null,
        ]);
    }

    public function edit(Request $request, Invoice $invoice): Response
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeWrite($user, $invoice);
        abort_unless($invoice->isDraft(), 404);
        $invoice->load('lines');

        return Inertia::render('finance/invoices/form', [
            'invoice' => [
                'id' => $invoice->id,
                'entityId' => $invoice->entity_id,
                'counterpartyId' => $invoice->counterparty_id,
                'partnerEntityId' => $invoice->partner_entity_id,
                'currency' => $invoice->currency_code,
                'issueDate' => $invoice->issue_date->toDateString(),
                'dueDate' => $invoice->due_date?->toDateString(),
                'supplyDate' => $invoice->supply_date?->toDateString(),
                'reference' => $invoice->reference,
                'notes' => $invoice->notes,
                'paymentOptions' => $invoice->payment_options ?? ['accounts' => [], 'wallets' => []],
                'lines' => $invoice->lines->map(fn (InvoiceLine $l) => [
                    'description' => $l->description,
                    'quantity' => Money::str(Money::of($l->quantity)),
                    'unit_price' => Money::str(Money::of($l->unit_price)),
                    'gl_account_id' => (string) $l->gl_account_id,
                    'tax_rate_id' => $l->tax_rate_id !== null ? (string) $l->tax_rate_id : '',
                ])->values(),
            ],
            'kind' => $invoice->kind->value,
            'navTab' => self::navTab($invoice->kind),
            'defaults' => ['entityId' => $invoice->entity_id, 'date' => $invoice->issue_date->toDateString()],
            ...$this->formOptions($user, $invoice->entity_id),
        ]);
    }

    public function update(Request $request, Invoice $invoice, Invoices $invoices): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeWrite($user, $invoice);

        try {
            $invoice = $invoices->saveDraft($this->validated($request, false), $user, $invoice);
            if ($request->boolean('issue')) {
                $this->authorizeWrite($user, $invoice);
                $invoice = $invoices->issue($invoice, $user);
            }
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $invoice->isDraft() ? __('Draft saved.') : __('Issued as :number.', ['number' => $invoice->number])]);

        return to_route('finance.invoices.show', $invoice);
    }

    public function destroy(Request $request, Invoice $invoice, Invoices $invoices): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeWrite($user, $invoice);
        $kind = $invoice->kind->value;

        try {
            $invoices->deleteDraft($invoice, $user);
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Draft deleted.')]);

        return to_route($kind === 'purchase' ? 'finance.bills.index' : 'finance.invoices.index');
    }

    public function issue(Request $request, Invoice $invoice, Invoices $invoices): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeWrite($user, $invoice);

        try {
            $invoice = $invoices->issue($invoice, $user);
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Issued as :number.', ['number' => $invoice->number])]);

        return back();
    }

    public function pay(Request $request, Invoice $invoice, Invoices $invoices): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeWrite($user, $invoice);
        $data = $request->validate([
            'money_account_id' => ['required', 'integer'],
            'date' => ['required', 'date_format:Y-m-d'],
            'received' => ['required'],
            'amount' => ['nullable'],
            'rate' => ['nullable'],
            'bank_import_row_id' => ['nullable', 'integer'],
            'partner_money_account_id' => ['nullable', 'integer'],
            'partner_paid' => ['nullable'],
        ]);

        try {
            $invoices->recordPayment($invoice, $data, $user);
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Payment recorded.')]);

        return back();
    }

    public function cancel(Request $request, Invoice $invoice, Invoices $invoices): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeWrite($user, $invoice);
        $data = $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'reason' => ['nullable', 'string', 'max:500']]);

        try {
            $credit = $invoices->cancel($invoice, $user, isset($data['date']) ? CarbonImmutable::parse($data['date']) : null, $data['reason'] ?? null);
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => $credit !== null ? __('Cancelled with credit note :number.', ['number' => $credit->number]) : __('Bill cancelled.')]);

        return back();
    }

    public function pdf(Request $request, Invoice $invoice): \Illuminate\Http\Response
    {
        Gate::authorize(Permission::FinanceView->value, $invoice->entity_id);

        return response(InvoiceDocument::pdf($invoice), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline').'; filename="'.InvoiceDocument::fileName($invoice).'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function send(Request $request, Invoice $invoice, Invoices $invoices): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $this->authorizeWrite($user, $invoice);
        abort_if($invoice->isDraft() || $invoice->kind !== InvoiceKind::Sales, 422);
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:190'], 'message' => ['nullable', 'string', 'max:2000']]);

        Notification::route('mail', $data['email'])->notify(new InvoiceSent($invoice, $data['message'] ?? null));
        $invoices->markSent($invoice);
        activity('finance')->causedBy($user)->performedOn($invoice)->event('invoice_sent')->withProperties(['to' => $data['email']])->log('invoice_sent');

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Sent to :email.', ['email' => $data['email']])]);

        return back();
    }

    // -------------------------------------------------------------- settings

    public function settings(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinancePost), 403);
        $entities = Entity::query()->accessibleBy($user, Permission::FinancePost)->orderBy('code')->get();
        $chosen = (int) $request->query('entity', (string) (CurrentEntity::id($request) ?? $entities->first()?->id));
        $entity = $entities->firstWhere('id', $chosen) ?? $entities->first();
        $year = CarbonImmutable::today()->year;

        return Inertia::render('finance/invoices/settings', [
            'entities' => $entities->map(fn (Entity $e) => ['id' => $e->id, 'code' => $e->code, 'name' => $e->name])->values(),
            'entity' => $entity === null ? null : [
                'id' => $entity->id,
                'code' => $entity->code,
                'country' => $entity->country,
                'prefix' => $entity->invoice_prefix,
                'defaultPrefix' => $entity->code.'-',
                'dueDays' => $entity->invoice_due_days,
                'footer' => $entity->invoice_footer,
                'next' => [
                    'sales' => Numbering::preview($entity, Numbering::SALES, $year),
                    'creditNote' => Numbering::preview($entity, Numbering::CREDIT_NOTE, $year),
                    'purchase' => Numbering::preview($entity, Numbering::PURCHASE, $year),
                ],
                'missing' => array_values(array_filter([
                    blank($entity->legal_name) ? __('Legal name') : null,
                    blank($entity->address) ? __('Address') : null,
                    blank($entity->country) ? __('Country') : null,
                    blank($entity->tax_id) && blank($entity->vat_id) ? __('Tax or VAT ID') : null,
                ])),
                'presets' => array_map(fn (array $p) => ['name' => $p['name'], 'rate' => $p['rate'], 'kind' => $p['kind']->value], TaxPresets::for($entity->country)),
            ],
            'taxRates' => $entity === null ? [] : TaxRate::query()->where('entity_id', $entity->id)->orderByDesc('is_active')->orderBy('name')->get()
                ->map(fn (TaxRate $r) => ['id' => $r->id, 'name' => $r->name, 'rate' => Money::str(Money::of((string) $r->rate)), 'kind' => $r->kind->value, 'note' => $r->note, 'active' => $r->is_active])->values(),
            'kinds' => TaxKind::options(),
        ]);
    }

    public function updateSettings(Request $request, Entity $entity): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $entity);
        $data = $request->validate([
            'prefix' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9\-\/_.]*$/'],
            'due_days' => ['required', 'integer', 'min:0', 'max:365'],
            'footer' => ['nullable', 'string', 'max:2000'],
        ]);
        $entity->update(['invoice_prefix' => filled($data['prefix'] ?? null) ? $data['prefix'] : null, 'invoice_due_days' => $data['due_days'], 'invoice_footer' => $data['footer'] ?? null]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Invoice settings saved.')]);

        return back();
    }

    public function storeTaxRate(Request $request, Entity $entity): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $entity);
        TaxRate::query()->create(['entity_id' => $entity->id, ...$this->taxRateData($request)]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Tax rate added.')]);

        return back();
    }

    public function updateTaxRate(Request $request, TaxRate $taxRate): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $taxRate->entity_id);
        $taxRate->update([...$this->taxRateData($request), 'is_active' => $request->boolean('active', true)]);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Tax rate saved.')]);

        return back();
    }

    public function installPresets(Request $request, Entity $entity): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $entity);
        $added = TaxPresets::install($entity);
        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('{0} The usual rates are already there.|{1} :count rate added.|[2,*] :count rates added.', $added, ['count' => $added])]);

        return back();
    }

    // --------------------------------------------------------------- helpers

    /** @return array<string, mixed> */
    private function taxRateData(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            // 21, 8.875 or 8,875: up to 100 with at most four decimals.
            'rate' => ['required', 'string', 'regex:/^\d{1,3}([.,]\d{1,4})?$/', function (string $attribute, mixed $value, \Closure $fail) {
                if (BigDecimal::of(str_replace(',', '.', (string) $value))->isGreaterThan(100)) {
                    $fail(__('A tax rate is at most 100%.'));
                }
            }],
            'kind' => ['required', Rule::enum(TaxKind::class)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $data['rate'] = str_replace(',', '.', (string) $data['rate']);

        return $data;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $create = true): array
    {
        return $request->validate([
            ...($create ? ['entity_id' => ['required', 'integer'], 'kind' => ['required', Rule::enum(InvoiceKind::class)]] : []),
            'counterparty_id' => ['nullable', 'integer'],
            'partner_entity_id' => ['nullable', 'integer'],
            'currency_code' => ['required', 'string', 'max:10'],
            'issue_date' => ['required', 'date_format:Y-m-d'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
            'supply_date' => ['nullable', 'date_format:Y-m-d'],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'rate' => ['nullable'],
            'payment_options' => ['nullable', 'array'],
            'payment_options.accounts' => ['nullable', 'array'],
            'payment_options.accounts.*' => ['integer'],
            'payment_options.wallets' => ['nullable', 'array'],
            'payment_options.wallets.*' => ['integer'],
            'lines' => ['required', 'array', 'min:1', 'max:200'],
            'lines.*.description' => ['nullable', 'string', 'max:2000'],
            'lines.*.quantity' => ['nullable'],
            'lines.*.unit_price' => ['nullable'],
            'lines.*.gl_account_id' => ['nullable', 'integer'],
            'lines.*.tax_rate_id' => ['nullable', 'integer'],
        ]);
    }

    private function canWrite(User $user, Invoice $invoice): bool
    {
        return $user->can(Permission::FinancePost->value, $invoice->entity_id)
            && ($invoice->partner_entity_id === null || $user->can(Permission::FinancePost->value, $invoice->partner_entity_id));
    }

    private function authorizeWrite(User $user, Invoice $invoice): void
    {
        Gate::forUser($user)->authorize(Permission::FinancePost->value, $invoice->entity_id);
        if ($invoice->partner_entity_id !== null) {
            Gate::forUser($user)->authorize(Permission::FinancePost->value, $invoice->partner_entity_id);
        }
    }

    /**
     * Where the money can come in (or go out): the company's accounts, the
     * buyer's accounts for an intercompany invoice, and pending statement lines
     * in the right direction to match.
     *
     * @return array<string, mixed>
     */
    private function paymentOptions(Invoice $invoice): array
    {
        $accounts = fn (int $entityId) => MoneyAccount::query()->active()->where('entity_id', $entityId)->orderBy('currency_code')->orderBy('name')
            ->get(['id', 'name', 'currency_code', 'type'])
            ->map(fn (MoneyAccount $m) => ['id' => $m->id, 'name' => $m->name, 'currency' => $m->currency_code, 'type' => $m->type->value])->values();
        $incoming = $invoice->kind === InvoiceKind::Sales;
        $rows = BankImportRow::query()->with('moneyAccount:id,name,currency_code')
            ->whereIn('status', ['pending', 'duplicate'])
            ->whereHas('moneyAccount', fn ($q) => $q->where('entity_id', $invoice->entity_id)->whereNull('archived_at'))
            ->where('amount', $incoming ? '>' : '<', 0)
            ->whereDate('date', '>=', $invoice->issue_date->subDays(7)->toDateString())
            ->orderByDesc('date')->limit(100)->get();

        return [
            'accounts' => $accounts($invoice->entity_id),
            'partnerAccounts' => $invoice->partner_entity_id !== null ? $accounts($invoice->partner_entity_id) : [],
            'bankLines' => $rows->map(fn (BankImportRow $r) => [
                'id' => $r->id,
                'accountId' => $r->money_account_id,
                'date' => $r->date->toDateString(),
                'amount' => Money::str(Money::of($r->amount)->abs()),
                'currency' => $r->moneyAccount->currency_code,
                'description' => $r->description ?? $r->reference,
            ])->values(),
            'today' => CarbonImmutable::today()->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    private function formOptions(User $user, ?int $keep = null): array
    {
        $entities = Entity::query()->accessibleBy($user, Permission::FinancePost)->selectable($keep)->orderBy('code')
            ->get(['id', 'code', 'name', 'functional_currency', 'country', 'invoice_due_days']);
        $ids = $entities->pluck('id');

        $accounts = GlAccount::query()->whereIn('entity_id', $ids)->where('is_postable', true)->where('is_active', true)
            ->whereNull('counterpart_entity_id')->whereDoesntHave('moneyAccount')
            ->whereIn('type', [AccountType::Revenue, AccountType::Expense, AccountType::Asset])
            ->where(fn ($q) => $q->whereNull('system_key')->orWhereNotIn('system_key', [...GlAccount::ENGINE_ONLY_KEYS, 'accounts_receivable', 'accounts_payable', 'vat_recoverable', 'owed_by_individuals']))
            ->orderBy('code')->get(['id', 'entity_id', 'code', 'name', 'type', 'is_intercompany']);

        return [
            'entities' => $entities->map(fn (Entity $e) => ['id' => $e->id, 'code' => $e->code, 'name' => $e->name, 'currency' => $e->functional_currency, 'country' => $e->country, 'dueDays' => $e->invoice_due_days])->values(),
            // Group companies a sale can go to (seen by the user, other than the seller).
            'groupEntities' => Entity::query()->accessibleBy($user, Permission::FinancePost)->orderBy('code')->get(['id', 'code', 'name'])->values(),
            'accounts' => $accounts->map(fn (GlAccount $a) => ['id' => $a->id, 'entityId' => $a->entity_id, 'label' => $a->code.' '.$a->name, 'type' => $a->type->value, 'intercompany' => $a->is_intercompany])->values(),
            'taxRates' => TaxRate::query()->whereIn('entity_id', $ids)->where('is_active', true)->orderBy('name')->get()
                ->map(fn (TaxRate $r) => ['id' => $r->id, 'entityId' => $r->entity_id, 'name' => $r->name, 'rate' => Money::str(Money::of((string) $r->rate)), 'kind' => $r->kind->value])->values(),
            'counterparties' => Counterparty::query()->active()->orderBy('name')->get(['id', 'name', 'country', 'tax_id', 'email'])
                ->map(fn (Counterparty $c) => ['id' => $c->id, 'name' => $c->name, 'country' => $c->country, 'hasTaxId' => filled($c->tax_id), 'email' => $c->email])->values(),
            'moneyAccounts' => MoneyAccount::query()->active()->whereIn('entity_id', $ids)->orderBy('currency_code')->orderBy('name')
                ->get(['id', 'entity_id', 'name', 'currency_code', 'type', 'identifier', 'pays_payroll'])
                ->map(fn (MoneyAccount $m) => ['id' => $m->id, 'entityId' => $m->entity_id, 'name' => $m->name, 'currency' => $m->currency_code, 'type' => $m->type->value, 'identifier' => $m->identifier])->values(),
            'wallets' => ! Modules::on(Module::Crypto) ? [] : Wallet::query()->where('is_active', true)->whereIn('entity_id', $ids)->with('tokens:id,wallet_id,token,currency_code')->orderBy('chain')->get()
                ->map(fn (Wallet $w) => [
                    'id' => $w->id, 'entityId' => $w->entity_id, 'label' => $w->label, 'address' => $w->address,
                    'network' => (string) config("crypto.chains.{$w->chain}.name", $w->chain),
                    'tokens' => $w->tokens->reject(fn ($t) => $t->isNative())->pluck('currency_code')->unique()->sort()->values()->all(),
                ])->values(),
            'currencies' => Currency::query()->where('is_active', true)->orderBy('code')->pluck('code'),
            'euCountries' => TaxPresets::euCountries(),
        ];
    }

    /** Which menu tab an invoice page belongs to (bills open under /finance/invoices/…). */
    private static function navTab(InvoiceKind $kind): string
    {
        return $kind === InvoiceKind::Purchase ? 'bills' : 'sales';
    }
}
