import { moneyInCategories } from '@/lib/money-in-categories';
import { Head, Link, useForm, type InertiaFormProps } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { useMemo, useState, type FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import {
    categoryName,
    PhoneCashflow,
} from '@/components/finance/phone-cashflow';
import { RateField } from '@/components/finance/rate-field';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    AmountInput,
    CategoryPicker,
    type CounterpartyOption,
    CounterpartyPicker,
    CurrencyPicker,
    EntityPicker,
    MoneyAccountPicker,
} from '@/components/finance/pickers';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { useIsMobile } from '@/hooks/use-mobile';
import { useTrans } from '@/hooks/use-trans';
import { sumDecimals } from '@/lib/money';
import drafts from '@/routes/finance/drafts';
import transactions from '@/routes/finance/transactions';

export type EntityOption = {
    id: number;
    code: string;
    name: string;
    currency: string;
};
export type MoneyAccountOption = {
    id: number;
    entityId: number;
    name: string;
    type: string;
    currency: string;
};
export type CategoryOption = {
    id: number;
    entityId: number;
    label: string;
    type: string;
};
type AccountOption = {
    id: number;
    entityId: number;
    label: string;
    type: string;
    currency: string | null;
};

/** App\Ledger\RecordingHabits, by entity id. */
export type Habits = {
    entityId: number | null;
    accounts: Record<string, number>;
    categories: Record<string, number[]>;
};

type Props = {
    type: 'expense' | 'income' | 'transfer' | 'intercompany' | 'manual';
    entry: {
        id: number;
        entityId: number;
        date: string;
        description: string;
        meta: Record<string, unknown>;
    } | null;
    defaults: { entityId: number | null; date: string };
    /** What this person usually records (new expense or income). */
    usual?: Habits | null;
    canAttach?: boolean;
    back?: 'drafts' | null;
    entities: EntityOption[];
    moneyAccounts: MoneyAccountOption[];
    expenseCategories: CategoryOption[];
    incomeCategories: CategoryOption[];
    accounts: AccountOption[];
    counterparties: { id: number; name: string }[];
    currencies: string[];
};

type ManualLine = {
    account_id: string;
    side: 'debit' | 'credit';
    amount: string;
    currency: string;
    rate: string;
    counterparty_id: string;
    description: string;
};

const str = (v: unknown): string =>
    typeof v === 'string'
        ? v
        : typeof v === 'number' || typeof v === 'boolean'
          ? String(v)
          : '';

export type TxForm = {
    entity_id: string;
    date: string;
    description: string;
    money_account_id: string;
    category_id: string;
    amount: string;
    rate: string;
    counterparty_id: string;
    from_entity_id: string;
    to_entity_id: string;
    from_account_id: string;
    to_account_id: string;
    amount_from: string;
    amount_to: string;
    rate_from: string;
    rate_to: string;
    lines: ManualLine[];
    post: boolean;
    files: File[];
    once: string;
};

export default function TransactionForm(props: Props) {
    const { t } = useTrans();
    const { type, entry, defaults, entities } = props;
    const meta = entry?.meta ?? {};

    const narrowNow = useIsMobile();
    // Decided once: turning the phone must not take half a form away.
    const [narrow] = useState(narrowNow);
    // A receipt being made ready: not sent yet, so nothing may be posted.
    const [preparing, setPreparing] = useState(false);
    const [added, setAdded] = useState<CounterpartyOption[]>([]);
    const counterparties = [...props.counterparties, ...added];
    // A phone asks for the amount first and fills in the rest; the same form
    // and the same checks.
    const phone = narrow && (type === 'expense' || type === 'income');
    const usual = phone ? props.usual : null;
    const firstEntity =
        entry?.entityId ??
        // The company the lists are narrowed to may be one only to look at.
        entities.find((e) => e.id === defaults.entityId)?.id ??
        usual?.entityId ??
        entities[0]?.id ??
        null;
    const [once] = useState(
        () => `${Date.now()}-${Math.random()}-${Math.random()}`,
    );
    const form = useForm<TxForm>({
        entity_id: str(firstEntity),
        date: entry?.date ?? defaults.date,
        description: entry?.description ?? '',
        // expense / income
        money_account_id: entry
            ? str(meta.money_account_id)
            : usualAccount(usual, props.moneyAccounts, str(firstEntity)),
        category_id: str(meta.category_id),
        amount: str(meta.amount),
        rate: str(meta.rate),
        counterparty_id: str(meta.counterparty_id),
        // transfer / intercompany
        from_entity_id: str(meta.from_entity_id ?? firstEntity),
        to_entity_id: str(meta.to_entity_id),
        from_account_id: str(meta.from_account_id),
        to_account_id: str(meta.to_account_id),
        amount_from: str(meta.amount_from),
        amount_to: str(meta.amount_to),
        rate_from: str(meta.rate_from),
        rate_to: str(meta.rate_to),
        // manual
        lines: (
            (meta.lines as ManualLine[] | undefined) ?? [
                emptyLine('debit'),
                emptyLine('credit'),
            ]
        ).map((l) => ({
            ...emptyLine(l.side),
            ...Object.fromEntries(
                Object.entries(l).map(([k, v]) => [k, str(v)]),
            ),
        })) as ManualLine[],
        post: false,
        files: [],
        once,
    });

    const titles: Record<Props['type'], string> = {
        expense: t('Record an expense'),
        income: t('Record income'),
        transfer: t('Transfer between accounts'),
        intercompany: t('Intercompany transfer'),
        manual: t('Manual journal entry'),
    };

    const submit = (post: boolean) => (e?: FormEvent) => {
        e?.preventDefault();
        form.transform(
            (data) =>
                ({
                    ...cleanPayload(type, { ...data, post }),
                    ...(phone && !data.description.trim()
                        ? {
                              description: describe(
                                  { ...props, counterparties },
                                  data,
                              ),
                          }
                        : {}),
                    ...(entry ? {} : { once, files: data.files }),
                }) as unknown as TxForm,
        );
        if (entry) {
            form.put(
                transactions.update.url(
                    entry.id,
                    props.back ? { query: { back: props.back } } : undefined,
                ),
                {
                    preserveScroll: true,
                },
            );
        } else {
            form.post(transactions.store.url(type), { preserveScroll: true });
        }
    };

    const errors = form.errors as Record<string, string | undefined>;

    return (
        <>
            <Head title={titles[type]} />
            <form
                onSubmit={submit(false)}
                className="flex max-w-4xl flex-col gap-6 p-4"
            >
                <PageHeader
                    title={titles[type]}
                    description={entry ? t('Editing a draft') : undefined}
                />

                {phone ? (
                    <PhoneCashflow
                        {...props}
                        type={type}
                        form={form}
                        errors={errors}
                        counterparties={counterparties}
                        onCounterpartyAdded={(c) =>
                            setAdded((list) => [...list, c])
                        }
                        onPreparing={setPreparing}
                        suggestion={describe(
                            { ...props, counterparties },
                            form.data,
                        )}
                        accountFor={(entityId) =>
                            usualAccount(usual, props.moneyAccounts, entityId)
                        }
                    />
                ) : (
                    <>
                        <Card>
                            <CardContent className="grid gap-4 pt-6 sm:grid-cols-3">
                                {type !== 'intercompany' && (
                                    <Field
                                        label={t('Entity')}
                                        id="entity_id"
                                        error={errors.entity_id}
                                    >
                                        <EntityPicker
                                            id="entity_id"
                                            entities={entities}
                                            value={form.data.entity_id}
                                            disabled={!!entry}
                                            onChange={(v) =>
                                                form.setData((d: TxForm) => ({
                                                    ...d,
                                                    entity_id: v,
                                                    money_account_id: '',
                                                    category_id: '',
                                                    from_account_id: '',
                                                    to_account_id: '',
                                                }))
                                            }
                                        />
                                    </Field>
                                )}
                                <Field
                                    label={t('Date')}
                                    id="date"
                                    error={errors.date}
                                >
                                    <Input
                                        id="date"
                                        type="date"
                                        value={form.data.date}
                                        onChange={(e) =>
                                            form.setData('date', e.target.value)
                                        }
                                        required
                                    />
                                </Field>
                            </CardContent>
                        </Card>

                        {(type === 'expense' || type === 'income') && (
                            <CashflowFields
                                {...props}
                                form={form}
                                errors={errors}
                            />
                        )}
                    </>
                )}
                {type === 'transfer' && (
                    <TransferFields {...props} form={form} errors={errors} />
                )}
                {type === 'intercompany' && (
                    <IntercompanyFields
                        {...props}
                        form={form}
                        errors={errors}
                    />
                )}
                {type === 'manual' && (
                    <ManualFields {...props} form={form} errors={errors} />
                )}

                {!phone && (
                    <Card>
                        <CardContent className="pt-6">
                            <div>
                                <Field
                                    label={t('Description')}
                                    id="description"
                                    error={errors.description}
                                >
                                    <Textarea
                                        id="description"
                                        rows={2}
                                        value={form.data.description}
                                        onChange={(e) =>
                                            form.setData(
                                                'description',
                                                e.target.value,
                                            )
                                        }
                                        required
                                        maxLength={500}
                                        placeholder={t(
                                            'What was it for? e.g. Figma team plan, November',
                                        )}
                                    />
                                </Field>
                            </div>
                        </CardContent>
                    </Card>
                )}

                <InputError message={errors.entry ?? errors.lines} />

                <div className="flex flex-wrap gap-2">
                    <Button
                        type="button"
                        onClick={submit(true)}
                        disabled={form.processing || preparing}
                    >
                        {form.processing && <Spinner />}
                        {t('Post')}
                    </Button>
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={form.processing || preparing}
                    >
                        {t('Save as draft')}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link
                            href={
                                props.back === 'drafts'
                                    ? drafts.index()
                                    : entry
                                      ? transactions.show(entry.id)
                                      : transactions.index()
                            }
                        >
                            {t('Cancel')}
                        </Link>
                    </Button>
                </div>
                <p className="text-xs text-muted-foreground">
                    {t(
                        'Posted entries are final: to correct one, reverse it and record it again.',
                    )}
                </p>
            </form>
        </>
    );
}

/** The account used last in these books, or the only one there is. */
function usualAccount(
    usual: Habits | null | undefined,
    accounts: MoneyAccountOption[],
    entityId: string,
): string {
    if (!usual) {
        return '';
    }
    const here = accounts.filter((a) => String(a.entityId) === entityId);
    const last = here.find((a) => a.id === usual.accounts[entityId]);

    return str((last ?? (here.length === 1 ? here[0] : null))?.id);
}

/** What an entry is called when nothing is typed: who got the money, or the category. */
function describe(props: Props, data: TxForm): string {
    const categories = [...props.expenseCategories, ...props.incomeCategories];

    return (
        props.counterparties.find((c) => String(c.id) === data.counterparty_id)
            ?.name ??
        categoryName(
            categories.find((c) => String(c.id) === data.category_id)?.label ??
                '',
        )
    );
}

function emptyLine(side: 'debit' | 'credit'): ManualLine {
    return {
        account_id: '',
        side,
        amount: '',
        currency: '',
        rate: '',
        counterparty_id: '',
        description: '',
    };
}

/** Send only the fields the type uses, with nulls for empty optionals. */
function cleanPayload(type: Props['type'], d: TxForm): Record<string, unknown> {
    const n = (v: unknown) => (v === '' || v === undefined ? null : v);
    const base = { date: d.date, description: d.description, post: d.post };

    switch (type) {
        case 'expense':
        case 'income':
            return {
                ...base,
                entity_id: Number(d.entity_id),
                money_account_id: n(d.money_account_id),
                category_id: n(d.category_id),
                amount: d.amount,
                rate: n(d.rate),
                counterparty_id: n(d.counterparty_id),
            };
        case 'transfer':
            return {
                ...base,
                entity_id: Number(d.entity_id),
                from_account_id: n(d.from_account_id),
                to_account_id: n(d.to_account_id),
                amount_from: d.amount_from,
                amount_to: n(d.amount_to),
                rate_from: n(d.rate_from),
                rate_to: n(d.rate_to),
            };
        case 'intercompany':
            return {
                ...base,
                from_entity_id: n(d.from_entity_id),
                to_entity_id: n(d.to_entity_id),
                from_account_id: n(d.from_account_id),
                to_account_id: n(d.to_account_id),
                amount_from: d.amount_from,
                amount_to: n(d.amount_to),
                rate_from: n(d.rate_from),
                rate_to: n(d.rate_to),
            };
        case 'manual':
            return {
                ...base,
                entity_id: Number(d.entity_id),
                lines: d.lines.map((l) => ({
                    account_id: n(l.account_id),
                    side: l.side,
                    amount: l.amount,
                    currency: n(l.currency),
                    rate: n(l.rate),
                    counterparty_id: n(l.counterparty_id),
                    description: n(l.description),
                })),
            };
    }
}

// --- shared bits ---------------------------------------------------------

export type FormApi = InertiaFormProps<TxForm>;
type SectionProps = Props & {
    form: FormApi;
    errors: Record<string, string | undefined>;
};

function Field({
    label,
    id,
    error,
    children,
}: {
    label: string;
    id: string;
    error?: string;
    children: React.ReactNode;
}) {
    return (
        <div className="grid content-start gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            <InputError message={error} />
        </div>
    );
}

function AccountSelect({
    id,
    accounts,
    value,
    onChange,
}: {
    id: string;
    accounts: MoneyAccountOption[];
    value: string;
    onChange: (v: string) => void;
}) {
    return (
        <MoneyAccountPicker
            id={id}
            accounts={accounts}
            value={value}
            onChange={onChange}
        />
    );
}

function useEntity(entities: EntityOption[], id: unknown) {
    return entities.find((e) => String(e.id) === String(id)) ?? null;
}

// --- expense / income ----------------------------------------------------

function CashflowFields({
    type,
    form,
    errors,
    entities,
    moneyAccounts,
    expenseCategories,
    incomeCategories,
    counterparties,
}: SectionProps) {
    const { t } = useTrans();
    const data = form.data;
    const entity = useEntity(entities, data.entity_id);
    const accounts = moneyAccounts.filter(
        (a) => String(a.entityId) === data.entity_id,
    );
    const categories = (
        type === 'expense'
            ? expenseCategories
            : moneyInCategories(incomeCategories, expenseCategories)
    ).filter((c) => String(c.entityId) === data.entity_id);
    const account = accounts.find(
        (a) => String(a.id) === data.money_account_id,
    );

    return (
        <Card>
            <CardContent className="grid gap-4 pt-6 sm:grid-cols-2">
                <Field
                    label={
                        type === 'expense' ? t('Paid from') : t('Received into')
                    }
                    id="money_account_id"
                    error={errors.money_account_id}
                >
                    <AccountSelect
                        id="money_account_id"
                        accounts={accounts}
                        value={data.money_account_id}
                        onChange={(v) => form.setData('money_account_id', v)}
                    />
                </Field>
                {account ? (
                    <>
                        <Field
                            label={t('Category')}
                            id="category_id"
                            error={errors.category_id}
                        >
                            <CategoryPicker
                                id="category_id"
                                categories={categories}
                                moneyIn={type !== 'expense'}
                                value={data.category_id}
                                onChange={(v) => form.setData('category_id', v)}
                            />
                        </Field>
                        <Field
                            label={t('Amount')}
                            id="amount"
                            error={errors.amount}
                        >
                            <AmountInput
                                id="amount"
                                currency={account?.currency}
                                value={data.amount}
                                onChange={(v) => form.setData('amount', v)}
                                required
                            />
                        </Field>
                        <Field
                            label={t('Counterparty')}
                            id="counterparty_id"
                            error={errors.counterparty_id}
                        >
                            <CounterpartyPicker
                                id="counterparty_id"
                                counterparties={counterparties}
                                value={data.counterparty_id}
                                onChange={(v) =>
                                    form.setData('counterparty_id', v)
                                }
                            />
                        </Field>
                        <RateField
                            id="rate"
                            from={account?.currency ?? null}
                            to={entity?.currency ?? null}
                            date={data.date}
                            value={data.rate}
                            onChange={(v) => form.setData('rate', v)}
                            error={errors.rate}
                        />
                    </>
                ) : (
                    <NextStep>
                        {t(
                            'Choose the account first: the amount is in its currency.',
                        )}
                    </NextStep>
                )}
            </CardContent>
        </Card>
    );
}

// --- transfer --------------------------------------------------------------

function TransferFields({
    form,
    errors,
    entities,
    moneyAccounts,
}: SectionProps) {
    const { t } = useTrans();
    const data = form.data;
    const entity = useEntity(entities, data.entity_id);
    const accounts = moneyAccounts.filter(
        (a) => String(a.entityId) === data.entity_id,
    );
    const from = accounts.find((a) => String(a.id) === data.from_account_id);
    const to = accounts.find((a) => String(a.id) === data.to_account_id);
    const converting = !!from && !!to && from.currency !== to.currency;

    return (
        <Card>
            <CardHeader>
                <CardDescription>
                    {t(
                        'Moves money between two accounts of the same entity. A conversion difference goes to FX gains and losses.',
                    )}
                </CardDescription>
            </CardHeader>
            <CardContent className="grid gap-4 sm:grid-cols-2">
                <Field
                    label={t('From account')}
                    id="from_account_id"
                    error={errors.from_account_id}
                >
                    <AccountSelect
                        id="from_account_id"
                        accounts={accounts}
                        value={data.from_account_id}
                        onChange={(v) => form.setData('from_account_id', v)}
                    />
                </Field>
                <Field
                    label={t('To account')}
                    id="to_account_id"
                    error={errors.to_account_id}
                >
                    <AccountSelect
                        id="to_account_id"
                        accounts={accounts}
                        value={data.to_account_id}
                        onChange={(v) => form.setData('to_account_id', v)}
                    />
                </Field>
                {from && to ? (
                    <>
                        <Field
                            label={t('Amount sent')}
                            id="amount_from"
                            error={errors.amount_from}
                        >
                            <AmountInput
                                id="amount_from"
                                currency={from?.currency}
                                value={data.amount_from}
                                onChange={(v) => form.setData('amount_from', v)}
                                required
                            />
                        </Field>
                        {converting && (
                            <Field
                                label={t('Amount received')}
                                id="amount_to"
                                error={errors.amount_to}
                            >
                                <AmountInput
                                    id="amount_to"
                                    currency={to?.currency}
                                    value={data.amount_to}
                                    onChange={(v) =>
                                        form.setData('amount_to', v)
                                    }
                                    required
                                />
                            </Field>
                        )}
                        <RateField
                            id="rate_from"
                            from={from?.currency ?? null}
                            to={entity?.currency ?? null}
                            date={data.date}
                            value={data.rate_from}
                            onChange={(v) => form.setData('rate_from', v)}
                            error={errors.rate_from}
                        />
                        {converting && (
                            <RateField
                                id="rate_to"
                                from={to.currency}
                                to={entity?.currency ?? null}
                                date={data.date}
                                value={data.rate_to}
                                onChange={(v) => form.setData('rate_to', v)}
                                error={errors.rate_to}
                            />
                        )}
                    </>
                ) : (
                    <NextStep>{t('Choose both accounts first.')}</NextStep>
                )}
            </CardContent>
        </Card>
    );
}

// --- intercompany ----------------------------------------------------------

function IntercompanyFields({
    form,
    errors,
    entities,
    moneyAccounts,
    entry,
}: SectionProps) {
    const { t } = useTrans();
    const data = form.data;
    const fromEntity = useEntity(entities, data.from_entity_id);
    const toEntity = useEntity(entities, data.to_entity_id);
    const fromAccounts = moneyAccounts.filter(
        (a) => String(a.entityId) === data.from_entity_id,
    );
    const toAccounts = moneyAccounts.filter(
        (a) => String(a.entityId) === data.to_entity_id,
    );
    const from = fromAccounts.find(
        (a) => String(a.id) === data.from_account_id,
    );
    const to = toAccounts.find((a) => String(a.id) === data.to_account_id);

    const entitySelect = (
        key: 'from_entity_id' | 'to_entity_id',
        accountKey: 'from_account_id' | 'to_account_id',
    ) => (
        <EntityPicker
            id={key}
            entities={entities}
            value={data[key]}
            disabled={!!entry}
            onChange={(v) =>
                form.setData((d: TxForm) => ({
                    ...d,
                    [key]: v,
                    [accountKey]: '',
                }))
            }
        />
    );

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Between entities')}</CardTitle>
                <CardDescription>
                    {t(
                        'Creates two linked entries: a receivable in the sending entity and a payable in the receiving one. They are posted and reversed together.',
                    )}
                </CardDescription>
            </CardHeader>
            <CardContent className="grid gap-4 sm:grid-cols-2">
                <Field
                    label={t('From entity')}
                    id="from_entity_id"
                    error={errors.from_entity_id}
                >
                    {entitySelect('from_entity_id', 'from_account_id')}
                </Field>
                <Field
                    label={t('To entity')}
                    id="to_entity_id"
                    error={errors.to_entity_id}
                >
                    {entitySelect('to_entity_id', 'to_account_id')}
                </Field>
                <Field
                    label={t('From account')}
                    id="from_account_id"
                    error={errors.from_account_id}
                >
                    <AccountSelect
                        id="from_account_id"
                        accounts={fromAccounts}
                        value={data.from_account_id}
                        onChange={(v) => form.setData('from_account_id', v)}
                    />
                </Field>
                <Field
                    label={t('To account')}
                    id="to_account_id"
                    error={errors.to_account_id}
                >
                    <AccountSelect
                        id="to_account_id"
                        accounts={toAccounts}
                        value={data.to_account_id}
                        onChange={(v) => form.setData('to_account_id', v)}
                    />
                </Field>
                {from && to ? (
                    <>
                        <Field
                            label={t('Amount sent')}
                            id="amount_from"
                            error={errors.amount_from}
                        >
                            <AmountInput
                                id="amount_from"
                                currency={from?.currency}
                                value={data.amount_from}
                                onChange={(v) => form.setData('amount_from', v)}
                                required
                            />
                        </Field>
                        <Field
                            label={t('Amount received')}
                            id="amount_to"
                            error={errors.amount_to}
                        >
                            <AmountInput
                                id="amount_to"
                                currency={to?.currency}
                                value={data.amount_to}
                                onChange={(v) => form.setData('amount_to', v)}
                                placeholder={
                                    from && to && from.currency === to.currency
                                        ? t('Same as sent')
                                        : undefined
                                }
                            />
                        </Field>
                        <RateField
                            id="rate_from"
                            from={from?.currency ?? null}
                            to={fromEntity?.currency ?? null}
                            date={data.date}
                            value={data.rate_from}
                            onChange={(v) => form.setData('rate_from', v)}
                            error={errors.rate_from}
                        />
                        <RateField
                            id="rate_to"
                            from={to?.currency ?? null}
                            to={toEntity?.currency ?? null}
                            date={data.date}
                            value={data.rate_to}
                            onChange={(v) => form.setData('rate_to', v)}
                            error={errors.rate_to}
                        />
                    </>
                ) : (
                    <NextStep>
                        {t('Choose both entities and accounts first.')}
                    </NextStep>
                )}
            </CardContent>
        </Card>
    );
}

// --- manual journal -------------------------------------------------------

function ManualFields({
    form,
    errors,
    entities,
    accounts,
    counterparties,
    currencies,
}: SectionProps) {
    const { t } = useTrans();
    const data = form.data;
    const entity = useEntity(entities, data.entity_id);
    const entityAccounts = useMemo(
        () => accounts.filter((a) => String(a.entityId) === data.entity_id),
        [accounts, data.entity_id],
    );

    const setLine = (i: number, patch: Partial<ManualLine>) =>
        form.setData(
            'lines',
            data.lines.map((l, j) => (j === i ? { ...l, ...patch } : l)),
        );

    // Running totals for lines already in the functional currency (others are
    // converted on the server at the day's rate).
    const totals = data.lines.reduce(
        (acc, l) => {
            const account = entityAccounts.find(
                (a) => String(a.id) === l.account_id,
            );
            const currency =
                account?.currency ?? (l.currency || entity?.currency);
            if (currency === entity?.currency && !l.rate) {
                acc[l.side] = sumDecimals([acc[l.side], l.amount || '0']);
            } else {
                acc.converted = true;
            }
            return acc;
        },
        { debit: '0', credit: '0', converted: false },
    );

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Lines')}</CardTitle>
                <CardDescription>
                    {t(
                        'Debits must equal credits in :currency. Lines in other currencies are converted at the day’s rate.',
                        { currency: entity?.currency ?? '' },
                    )}
                </CardDescription>
            </CardHeader>
            <CardContent className="space-y-3">
                {data.lines.map((line, i) => {
                    const account = entityAccounts.find(
                        (a) => String(a.id) === line.account_id,
                    );
                    const currency =
                        account?.currency ??
                        (line.currency || entity?.currency || '');
                    return (
                        <div
                            key={i}
                            className="grid gap-2 rounded-md border p-3 sm:grid-cols-[2fr_7rem_8rem_6rem_auto]"
                        >
                            <Combobox
                                aria-label={t('Account')}
                                value={line.account_id}
                                onChange={(v) => setLine(i, { account_id: v })}
                                placeholder={t('Choose an account')}
                                options={entityAccounts.map((a) => ({
                                    value: String(a.id),
                                    label: a.label,
                                    hint: a.currency ?? undefined,
                                }))}
                            />
                            <NativeSelect
                                aria-label={t('Side')}
                                value={line.side}
                                onChange={(e) =>
                                    setLine(i, {
                                        side: e.target
                                            .value as ManualLine['side'],
                                    })
                                }
                            >
                                <option value="debit">{t('Debit')}</option>
                                <option value="credit">{t('Credit')}</option>
                            </NativeSelect>
                            <Input
                                aria-label={t('Amount')}
                                inputMode="decimal"
                                value={line.amount}
                                onChange={(e) =>
                                    setLine(i, { amount: e.target.value })
                                }
                                placeholder={t('Amount')}
                            />
                            <CurrencyPicker
                                aria-label={t('Currency')}
                                className="w-32"
                                currencies={currencies}
                                value={
                                    account?.currency ??
                                    (line.currency || entity?.currency || '')
                                }
                                disabled={!!account?.currency}
                                onChange={(v) => setLine(i, { currency: v })}
                            />
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                aria-label={t('Remove line')}
                                disabled={data.lines.length <= 2}
                                onClick={() =>
                                    form.setData(
                                        'lines',
                                        data.lines.filter((_, j) => j !== i),
                                    )
                                }
                            >
                                <Trash2 />
                            </Button>
                            <div className="grid gap-2 sm:col-span-5 sm:grid-cols-3">
                                <Input
                                    aria-label={t('Line description')}
                                    value={line.description}
                                    onChange={(e) =>
                                        setLine(i, {
                                            description: e.target.value,
                                        })
                                    }
                                    placeholder={t(
                                        'Line description (optional)',
                                    )}
                                />
                                <CounterpartyPicker
                                    aria-label={t('Counterparty')}
                                    counterparties={counterparties}
                                    value={line.counterparty_id}
                                    onChange={(v) =>
                                        setLine(i, { counterparty_id: v })
                                    }
                                />
                                {currency &&
                                    entity &&
                                    currency !== entity.currency && (
                                        <Input
                                            aria-label={t('Rate')}
                                            inputMode="decimal"
                                            value={line.rate}
                                            onChange={(e) =>
                                                setLine(i, {
                                                    rate: e.target.value,
                                                })
                                            }
                                            placeholder={t(
                                                'Rate (empty = stored rate)',
                                            )}
                                        />
                                    )}
                            </div>
                            <InputError
                                className="sm:col-span-5"
                                message={
                                    errors[`lines.${i}.account_id`] ??
                                    errors[`lines.${i}.amount`] ??
                                    errors[`lines.${i}.rate`]
                                }
                            />
                        </div>
                    );
                })}
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() =>
                            form.setData('lines', [
                                ...data.lines,
                                emptyLine('debit'),
                            ])
                        }
                    >
                        <Plus />
                        {t('Add line')}
                    </Button>
                    <p className="text-sm text-muted-foreground tabular-nums">
                        {t('Debit :d · Credit :c', {
                            d: totals.debit,
                            c: totals.credit,
                        })}
                        {totals.converted && ` ${t('(+ converted lines)')}`}
                    </p>
                </div>
            </CardContent>
        </Card>
    );
}

TransactionForm.layout = {
    breadcrumbs: [{ title: 'Transactions', href: transactions.index() }],
};

/** Placeholder for fields that appear after an earlier choice. */
function NextStep({ children }: { children: React.ReactNode }) {
    return (
        <p className="rounded-md border border-dashed px-3 py-2 text-sm text-muted-foreground sm:col-span-2">
            {children}
        </p>
    );
}
