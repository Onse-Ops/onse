<?php

namespace App\Http\Controllers\Finance;

use App\Actions\SetArchived;
use App\Enums\JournalStatus;
use App\Enums\MoneyAccountType;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Ledger\ChartOfAccounts;
use App\Ledger\LedgerException;
use App\Ledger\Operations\OperationSupport;
use App\Ledger\Operations\RecordOpeningBalance;
use App\Ledger\Reports\Balances;
use App\Models\Currency;
use App\Models\Entity;
use App\Models\MoneyAccount;
use App\Models\Person;
use App\Models\User;
use App\Models\WalletToken;
use App\Support\CurrentEntity;
use App\Support\Settings;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class MoneyAccountController extends Controller
{
    public function index(Request $request, Balances $balances): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($user->access()->canAnywhere(Permission::FinanceView), 403);

        $current = CurrentEntity::get($request);
        $archived = $request->boolean('archived');
        $reporting = Settings::reportingCurrency();
        $today = CarbonImmutable::today();

        $accounts = MoneyAccount::query()
            ->with(['entity:id,code,name,functional_currency', 'person:id,legal_name,preferred_name', 'glAccount:id,code'])
            ->whereIn('entity_id', Entity::query()->accessibleBy($user, Permission::FinanceView)->select('id'))
            ->when($current && $user->can(Permission::FinanceView->value, $current), fn ($q) => $q->where('entity_id', $current->id))
            ->when($archived, fn ($q) => $q->whereNotNull('archived_at'), fn ($q) => $q->whereNull('archived_at'))
            ->orderBy('entity_id')->orderBy('name')
            ->get();

        $sums = $balances->forAccounts($accounts, $today, $reporting);

        // How much each account is used: posted entries touching it, and the last one.
        $usage = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.status', JournalStatus::Posted->value)
            ->whereIn('journal_lines.gl_account_id', $accounts->pluck('gl_account_id'))
            ->groupBy('journal_lines.gl_account_id')
            ->selectRaw('journal_lines.gl_account_id as gl, count(distinct journal_lines.journal_entry_id) as entries, max(journal_entries.date) as last_date')
            ->get()->keyBy('gl');

        // Exact totals (cash vs owed to people) in the reporting currency.
        $assets = BigDecimal::zero();
        $owed = BigDecimal::zero();
        $incomplete = false;
        foreach ($accounts as $m) {
            $value = $sums[$m->id]['reporting'] ?? null;
            if ($value === null) {
                $incomplete = true;

                continue;
            }
            $m->type->isLiability() ? $owed = $owed->plus($value) : $assets = $assets->plus($value);
        }

        return Inertia::render('finance/money-accounts/index', [
            'accounts' => $accounts->map(fn (MoneyAccount $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'type' => $m->type->value,
                'typeLabel' => $m->type->label(),
                'currency' => $m->currency_code,
                'institution' => $m->institution,
                'identifier' => $m->identifier,
                'person' => $m->person?->displayName(),
                'entity' => ['id' => $m->entity->id, 'code' => $m->entity->code, 'currency' => $m->entity->functional_currency],
                'glAccountId' => $m->gl_account_id,
                'glCode' => $m->glAccount->code,
                'archived' => $m->archived_at !== null,
                'canManage' => $user->can(Permission::FinancePost->value, $m->entity_id),
                'balance' => $sums[$m->id] ?? null,
                'entries' => (int) ($usage[$m->gl_account_id]->entries ?? 0),
                'lastUsed' => isset($usage[$m->gl_account_id]) ? substr((string) $usage[$m->gl_account_id]->last_date, 0, 10) : null,
            ])->values(),
            'reportingCurrency' => $reporting,
            'totals' => ['assets' => (string) $assets, 'owed' => (string) $owed, 'incomplete' => $incomplete],
            'filters' => ['archived' => $archived],
            'canCreate' => $user->access()->canAnywhere(Permission::FinancePost),
        ]);
    }

    public function create(Request $request): Response
    {
        abort_unless($request->user()->access()->canAnywhere(Permission::FinancePost), 403);

        return Inertia::render('finance/money-accounts/form', [
            'account' => null,
            'defaults' => ['entityId' => CurrentEntity::id($request)],
            ...$this->formOptions($request->user()),
        ]);
    }

    public function store(Request $request, RecordOpeningBalance $opening, OperationSupport $support): RedirectResponse
    {
        $data = $request->validate([
            'entity_id' => ['required', 'integer', 'exists:entities,id'],
            ...$this->rules(),
            'type' => ['required', Rule::enum(MoneyAccountType::class)],
            'currency_code' => ['required', Rule::exists('currencies', 'code')],
            'person_id' => ['nullable', 'required_if:type,personal', 'integer', Rule::exists('persons', 'id')->whereNull('archived_at')],
            'opening_balance' => ['nullable'],
            'opening_date' => ['nullable', 'required_with:opening_balance', 'date_format:Y-m-d'],
            'opening_rate' => ['nullable'],
        ]);

        $entity = Entity::query()->whereKey($data['entity_id'])->firstOrFail();
        Gate::authorize(Permission::FinancePost->value, $entity);
        $type = MoneyAccountType::from($data['type']);

        try {
            $account = DB::transaction(function () use ($data, $entity, $type, $opening, $support, $request) {
                $gl = ChartOfAccounts::createChild(
                    ChartOfAccounts::system($entity, $type->parentSystemKey()),
                    $data['name'].' ('.$data['currency_code'].')',
                    ['currency_code' => $data['currency_code']],
                );

                $account = MoneyAccount::query()->create([
                    'entity_id' => $entity->id,
                    'gl_account_id' => $gl->id,
                    'name' => $data['name'],
                    'type' => $type,
                    'currency_code' => $data['currency_code'],
                    'institution' => $data['institution'] ?? null,
                    'identifier' => $data['identifier'] ?? null,
                    'person_id' => $type === MoneyAccountType::Personal ? $data['person_id'] : null,
                    'notes' => $data['notes'] ?? null,
                ]);

                if (filled($data['opening_balance'] ?? null)) {
                    $amount = $support->amount($data['opening_balance'], 'opening_balance', $data['currency_code']);
                    if (! $amount->isZero()) {
                        $opening->handle($account->load('entity', 'glAccount'), $amount, CarbonImmutable::parse($data['opening_date'])->startOfDay(), $data['opening_rate'] ?? null, $request->user());
                    }
                }

                return $account;
            });
        } catch (LedgerException $e) {
            throw $e->toValidation();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account created.')]);

        return to_route('finance.money-accounts.index');
    }

    public function edit(Request $request, MoneyAccount $moneyAccount): Response
    {
        Gate::authorize(Permission::FinancePost->value, $moneyAccount->entity_id);
        $unused = $moneyAccount->isUnused();

        return Inertia::render('finance/money-accounts/form', [
            'account' => [
                'id' => $moneyAccount->id,
                'entityId' => $moneyAccount->entity_id,
                'name' => $moneyAccount->name,
                'type' => $moneyAccount->type->value,
                'currency' => $moneyAccount->currency_code,
                'institution' => $moneyAccount->institution,
                'identifier' => $moneyAccount->identifier,
                'personId' => $moneyAccount->person_id,
                'notes' => $moneyAccount->notes,
                'archived' => $moneyAccount->archived_at !== null,
                // Mistakes can be fixed (or the account deleted) until something uses it.
                'currencyEditable' => $unused && $moneyAccount->type !== MoneyAccountType::CryptoWallet,
                'types' => $unused ? array_map(fn (MoneyAccountType $t) => $t->value, $moneyAccount->type->interchangeable()) : [$moneyAccount->type->value],
                'deletable' => $unused && $moneyAccount->type !== MoneyAccountType::CryptoWallet,
                // Its name comes from the wallet label, edited on the wallet.
                'wallet' => $this->walletOf($request->user(), $moneyAccount),
            ],
            'defaults' => ['entityId' => $moneyAccount->entity_id],
            ...$this->formOptions($request->user(), $moneyAccount->entity_id),
        ]);
    }

    public function update(Request $request, MoneyAccount $moneyAccount): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $moneyAccount->entity_id);

        // Entity and type are fixed; the currency only while nothing uses the account.
        $data = $request->validate([
            ...$this->rules(),
            'currency_code' => ['sometimes', Rule::exists('currencies', 'code')->where('is_active', true)],
            'type' => ['sometimes', Rule::enum(MoneyAccountType::class)],
        ]);

        DB::transaction(function () use ($moneyAccount, $data) {
            /** @var MoneyAccount $account */
            $account = MoneyAccount::query()->with('glAccount')->whereKey($moneyAccount->id)->lockForUpdate()->firstOrFail();
            $currency = $data['currency_code'] ?? $account->currency_code;
            $type = isset($data['type']) ? MoneyAccountType::from($data['type']) : $account->type;
            unset($data['currency_code'], $data['type']);

            if ($type !== $account->type) {
                if (! in_array($type, $account->type->interchangeable(), true)) {
                    throw ValidationException::withMessages(['type' => __('This account cannot become that type. Open a new account instead.')]);
                }
                if (! $account->isUnused()) {
                    throw ValidationException::withMessages(['type' => __('The type cannot change: the account is already used. Archive it and open a new one.')]);
                }
                $data['type'] = $type;
            }

            if ($currency !== $account->currency_code) {
                if ($account->type === MoneyAccountType::CryptoWallet || ! $account->isUnused()) {
                    throw ValidationException::withMessages(['currency_code' => __('The currency cannot change: the account is already used. Archive it and open a new one.')]);
                }
                $gl = $account->glAccount;
                $suffix = ' ('.$account->currency_code.')';
                $gl->update([
                    'currency_code' => $currency,
                    'name' => str_ends_with($gl->name, $suffix) ? substr($gl->name, 0, -strlen($suffix)).' ('.$currency.')' : $gl->name,
                ]);
                $data['currency_code'] = $currency;
            }

            // A wallet's accounts are named after the wallet: rename it there.
            if ($account->type !== MoneyAccountType::CryptoWallet) {
                $account->rename($data['name']);
            }
            unset($data['name']);
            $account->update($data);
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account saved.')]);

        return to_route('finance.money-accounts.index');
    }

    /**
     * Delete an account created by mistake, with its GL account. Only while
     * nothing uses it; otherwise archive it.
     */
    public function destroy(Request $request, MoneyAccount $moneyAccount): RedirectResponse
    {
        Gate::authorize(Permission::FinancePost->value, $moneyAccount->entity_id);

        DB::transaction(function () use ($moneyAccount) {
            /** @var MoneyAccount $account */
            $account = MoneyAccount::query()->with('glAccount')->whereKey($moneyAccount->id)->lockForUpdate()->firstOrFail();
            if ($account->type === MoneyAccountType::CryptoWallet || ! $account->isUnused()) {
                throw ValidationException::withMessages(['account' => __('This account is already used, so it cannot be deleted. Archive it instead.')]);
            }
            $gl = $account->glAccount;
            $account->delete();
            $gl->delete();
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account deleted.')]);

        return to_route('finance.money-accounts.index');
    }

    public function archive(Request $request, MoneyAccount $moneyAccount, SetArchived $archive): RedirectResponse
    {
        $archive->moneyAccount($request->user(), $moneyAccount);

        Inertia::flash('toast', ['type' => 'success', 'message' => $moneyAccount->archived_at ? __('Account archived.') : __('Account restored.')]);

        return back();
    }

    /** @return array{id: int, label: string, editable: bool}|null */
    private function walletOf(User $user, MoneyAccount $account): ?array
    {
        $wallet = WalletToken::query()->where('money_account_id', $account->id)->with('wallet:id,label,entity_id')->first()?->wallet;

        return $wallet === null ? null : [
            'id' => $wallet->id,
            'label' => $wallet->label,
            'editable' => $user->can(Permission::WalletsManage->value, $wallet->entity_id),
        ];
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'institution' => ['nullable', 'string', 'max:120'],
            'identifier' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, mixed> */
    private function formOptions(User $user, ?int $keep = null): array
    {
        return [
            'entities' => Entity::query()->accessibleBy($user, Permission::FinancePost)->selectable($keep)->orderBy('code')->get(['id', 'code', 'name', 'functional_currency']),
            'types' => MoneyAccountType::options(),
            'currencies' => Currency::query()->where('is_active', true)->orderByRaw("case when kind = 'fiat' then 0 else 1 end")->orderBy('code')->get(['code', 'name', 'kind']),
            'persons' => Person::query()->active()->orderBy('legal_name')->get(['id', 'legal_name', 'preferred_name'])
                ->map(fn (Person $p) => ['id' => $p->id, 'name' => $p->displayName()]),
        ];
    }
}
