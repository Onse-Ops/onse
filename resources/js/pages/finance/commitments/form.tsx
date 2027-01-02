import { Head, Link, useForm } from '@inertiajs/react';
import { Trash2, X } from 'lucide-react';
import type { FormEvent, ReactNode } from 'react';
import { HistoryButton } from '@/components/activity/activity-card';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import {
    AmountInput,
    CategoryPicker,
    CounterpartyPicker,
    CurrencyPicker,
    EntityPicker,
    MoneyAccountPicker,
} from '@/components/finance/pickers';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import { action } from '@/lib/action';
import { formatDate, todayLocal } from '@/lib/intl';
import cardRoutes from '@/routes/finance/cards';
import commitments from '@/routes/finance/commitments';

type Commitment = {
    id: number;
    entity_id: number;
    type: 'expense' | 'income';
    description: string;
    counterparty_id: number | null;
    money_account_id: number;
    category_id: number;
    currency_code: string;
    amount: string;
    amount_min: string | null;
    amount_max: string | null;
    every_months: number;
    next_date: string;
    end_date: string | null;
    is_active: boolean;
    payment_method: string | null;
    payment_card_id: number | null;
    grace_days: number;
    counterparty_document_id: number | null;
    renews_on: string | null;
    notice_days: number | null;
    auto_renew: boolean;
    creates_drafts: boolean;
    notes: string | null;
    responsible_ids: number[];
};

type Props = {
    commitment: Commitment | null;
    /** From a counterparty's page: a new one with them. */
    counterpartyId: number | null;
    currentUserId: number;
    entities: { id: number; code: string; name: string }[];
    moneyAccounts: {
        id: number;
        entityId: number;
        name: string;
        type: string;
        currency: string;
    }[];
    expenseCategories: { id: number; entityId: number; label: string }[];
    incomeCategories: { id: number; entityId: number; label: string }[];
    counterparties: { id: number; name: string }[];
    currencies: string[];
    methods: { value: string; label: string }[];
    cards: {
        id: number;
        entityId: number;
        name: string;
        accountId: number | null;
        expiresOn: string;
    }[];
    documents: {
        id: number;
        entityId: number;
        counterpartyId: number;
        name: string;
    }[];
    users: { id: number; name: string }[];
};

const str = (v: number | string | null | undefined) =>
    v === null || v === undefined ? '' : String(v);

export default function CommitmentForm({
    commitment: c,
    counterpartyId,
    currentUserId,
    ...options
}: Props) {
    const { t, locale } = useTrans();
    const form = useForm({
        entity_id: str(
            c?.entity_id ??
                (options.entities.length === 1 ? options.entities[0].id : ''),
        ),
        type: c?.type ?? 'expense',
        description: c?.description ?? '',
        counterparty_id: str(c?.counterparty_id ?? counterpartyId),
        money_account_id: str(c?.money_account_id),
        category_id: str(c?.category_id),
        currency_code: c?.currency_code ?? '',
        amount: c?.amount ?? '',
        varies: !!c?.amount_min,
        amount_min: c?.amount_min ?? '',
        amount_max: c?.amount_max ?? '',
        every_months: str(c?.every_months ?? 1),
        next_date: c?.next_date ?? todayLocal(),
        end_date: c?.end_date ?? '',
        is_active: c?.is_active ?? true,
        payment_method: c ? (c.payment_method ?? '') : 'card',
        payment_card_id: str(c?.payment_card_id),
        grace_days: str(c?.grace_days ?? 3),
        counterparty_document_id: str(c?.counterparty_document_id),
        renews_on: c?.renews_on ?? '',
        notice_days: str(c?.notice_days),
        auto_renew: c?.auto_renew ?? false,
        creates_drafts: c?.creates_drafts ?? false,
        notes: c?.notes ?? '',
        responsible_ids: c?.responsible_ids ?? [currentUserId],
    });
    const d = form.data;
    const errors = form.errors as Record<string, string | undefined>;
    const income = d.type === 'income';
    const ofEntity = <T extends { entityId: number }>(list: T[]) =>
        list.filter((x) => String(x.entityId) === d.entity_id);
    const accounts = ofEntity(options.moneyAccounts);
    const account = accounts.find((m) => String(m.id) === d.money_account_id);
    const categories = ofEntity(
        income ? options.incomeCategories : options.expenseCategories,
    );
    const cards = ofEntity(options.cards);
    const card = cards.find((x) => String(x.id) === d.payment_card_id);
    const contracts = ofEntity(options.documents).filter(
        (x) => String(x.counterpartyId) === d.counterparty_id,
    );
    const currency = d.currency_code || account?.currency || '';
    const foreign = !!account && currency !== account.currency;

    const pickAccount = (v: string) => {
        const next = accounts.find((m) => String(m.id) === v);
        form.setData((x) => ({
            ...x,
            money_account_id: v,
            // Follows the account until someone chose another currency.
            currency_code:
                !x.currency_code || x.currency_code === account?.currency
                    ? (next?.currency ?? '')
                    : x.currency_code,
        }));
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform(({ varies, ...x }) => ({
            ...x,
            counterparty_id: x.counterparty_id || null,
            currency_code: currency || null,
            amount_min: varies ? x.amount_min || null : null,
            amount_max: varies ? x.amount_max || null : null,
            end_date: x.end_date || null,
            payment_method: x.payment_method || null,
            payment_card_id:
                x.payment_method === 'card' ? x.payment_card_id || null : null,
            counterparty_document_id: x.counterparty_document_id || null,
            renews_on: x.renews_on || null,
            notice_days: x.renews_on ? x.notice_days || null : null,
            auto_renew: !!x.renews_on && x.auto_renew,
            creates_drafts: !foreign && x.creates_drafts,
            notes: x.notes || null,
        }));
        if (c) {
            form.put(commitments.update.url(c.id));
        } else {
            form.post(commitments.store.url());
        }
    };

    const title = c ? c.description : t('Add commitment');

    return (
        <>
            <Head title={title} />
            <form
                onSubmit={submit}
                className="flex max-w-3xl flex-col gap-6 p-4"
            >
                <PageHeader
                    title={title}
                    actions={
                        c && (
                            <>
                                <HistoryButton subject={`Commitment:${c.id}`} />
                                <ConfirmButton
                                    title={t('Delete this commitment?')}
                                    description={t(
                                        'Transactions already recorded stay. To stop it but keep it, untick Active instead.',
                                    )}
                                    confirmLabel={t('Delete')}
                                    onConfirm={() =>
                                        action.delete(
                                            commitments.destroy.url(c.id),
                                        )
                                    }
                                >
                                    <Trash2 />
                                </ConfirmButton>
                            </>
                        )
                    }
                />

                <Card>
                    <CardHeader>
                        <CardTitle>{t('What it is')}</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-4 sm:grid-cols-2">
                        <F
                            id="c-entity"
                            label={t('Our company')}
                            error={errors.entity_id}
                        >
                            <EntityPicker
                                id="c-entity"
                                entities={options.entities}
                                value={d.entity_id}
                                disabled={!!c}
                                onChange={(v) =>
                                    form.setData((x) => ({
                                        ...x,
                                        entity_id: v,
                                        money_account_id: '',
                                        category_id: '',
                                        currency_code: '',
                                        payment_card_id: '',
                                        counterparty_document_id: '',
                                    }))
                                }
                            />
                        </F>
                        <F id="c-type" label={t('Direction')}>
                            <NativeSelect
                                id="c-type"
                                value={d.type}
                                onChange={(e) =>
                                    form.setData((x) => ({
                                        ...x,
                                        type: e.target.value as
                                            | 'expense'
                                            | 'income',
                                        category_id: '',
                                    }))
                                }
                            >
                                <option value="expense">{t('We pay')}</option>
                                <option value="income">
                                    {t('We receive')}
                                </option>
                            </NativeSelect>
                        </F>
                        <F
                            id="c-name"
                            label={t('Name')}
                            error={errors.description}
                        >
                            <Input
                                id="c-name"
                                value={d.description}
                                maxLength={255}
                                placeholder={t('e.g. Google Workspace')}
                                onChange={(e) =>
                                    form.setData('description', e.target.value)
                                }
                                required
                            />
                        </F>
                        <F
                            id="c-cp"
                            label={t('Counterparty')}
                            error={errors.counterparty_id}
                        >
                            <CounterpartyPicker
                                id="c-cp"
                                counterparties={options.counterparties}
                                value={d.counterparty_id}
                                onChange={(v) =>
                                    form.setData((x) => ({
                                        ...x,
                                        counterparty_id: v,
                                        counterparty_document_id: '',
                                    }))
                                }
                            />
                        </F>
                    </CardContent>
                </Card>

                {!d.entity_id ? (
                    <p className="rounded-md border border-dashed px-3 py-2 text-sm text-muted-foreground">
                        {t(
                            'Choose our company first: accounts and categories are its own.',
                        )}
                    </p>
                ) : (
                    <>
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('How it is paid')}</CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-4 sm:grid-cols-2">
                                <F
                                    id="c-method"
                                    label={t('Method')}
                                    error={errors.payment_method}
                                >
                                    <NativeSelect
                                        id="c-method"
                                        value={d.payment_method}
                                        onChange={(e) =>
                                            form.setData(
                                                'payment_method',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    >
                                        {!d.payment_method && (
                                            <option value="">
                                                {t('Not set')}
                                            </option>
                                        )}
                                        {options.methods.map((m) => (
                                            <option
                                                key={m.value}
                                                value={m.value}
                                            >
                                                {m.label}
                                            </option>
                                        ))}
                                    </NativeSelect>
                                </F>
                                {d.payment_method === 'card' && (
                                    <F
                                        id="c-card"
                                        label={t('Card')}
                                        error={errors.payment_card_id}
                                    >
                                        {cards.length === 0 ? (
                                            <p className="text-sm text-muted-foreground">
                                                {t(
                                                    'No cards of this company yet.',
                                                )}{' '}
                                                <Link
                                                    href={cardRoutes.index()}
                                                    className="underline underline-offset-4"
                                                >
                                                    {t('Add a card')}
                                                </Link>
                                            </p>
                                        ) : (
                                            <Combobox
                                                id="c-card"
                                                value={d.payment_card_id}
                                                clearable
                                                clearLabel={t('Not chosen')}
                                                placeholder={t('Choose a card')}
                                                onChange={(v) => {
                                                    const next = cards.find(
                                                        (x) =>
                                                            String(x.id) === v,
                                                    );
                                                    form.setData(
                                                        'payment_card_id',
                                                        v,
                                                    );
                                                    // A card draws on its account.
                                                    if (
                                                        next?.accountId &&
                                                        !d.money_account_id
                                                    ) {
                                                        pickAccount(
                                                            String(
                                                                next.accountId,
                                                            ),
                                                        );
                                                    }
                                                }}
                                                options={cards.map((x) => ({
                                                    value: String(x.id),
                                                    label: x.name,
                                                    hint: formatDate(
                                                        x.expiresOn,
                                                        locale,
                                                    ),
                                                }))}
                                            />
                                        )}
                                        {card &&
                                            card.expiresOn < d.next_date && (
                                                <p className="text-xs text-muted-foreground">
                                                    {t(
                                                        'This card expires before the next date.',
                                                    )}
                                                </p>
                                            )}
                                    </F>
                                )}
                                <F
                                    id="c-account"
                                    label={
                                        income
                                            ? t('Received into')
                                            : t('Paid from')
                                    }
                                    error={errors.money_account_id}
                                >
                                    <MoneyAccountPicker
                                        id="c-account"
                                        accounts={accounts}
                                        value={d.money_account_id}
                                        onChange={pickAccount}
                                    />
                                    {accounts.length === 0 && (
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'This entity has no accounts yet.',
                                            )}
                                        </p>
                                    )}
                                </F>
                                <F
                                    id="c-cat"
                                    label={t('Category')}
                                    error={errors.category_id}
                                >
                                    <CategoryPicker
                                        id="c-cat"
                                        categories={categories}
                                        value={d.category_id}
                                        onChange={(v) =>
                                            form.setData('category_id', v)
                                        }
                                    />
                                </F>
                                <F
                                    id="c-currency"
                                    label={t('Currency')}
                                    error={errors.currency_code}
                                >
                                    <CurrencyPicker
                                        id="c-currency"
                                        currencies={options.currencies}
                                        value={currency}
                                        onChange={(v) =>
                                            form.setData('currency_code', v)
                                        }
                                    />
                                    {foreign && (
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'Charged in :currency, paid from a :account account.',
                                                {
                                                    currency,
                                                    account: account.currency,
                                                },
                                            )}
                                        </p>
                                    )}
                                </F>
                                <F
                                    id="c-amount"
                                    label={
                                        d.varies
                                            ? t('Usual amount')
                                            : t('Amount')
                                    }
                                    error={errors.amount}
                                >
                                    <AmountInput
                                        id="c-amount"
                                        currency={currency}
                                        value={d.amount}
                                        onChange={(v) =>
                                            form.setData('amount', v)
                                        }
                                        required
                                    />
                                </F>
                                <Check
                                    checked={d.varies}
                                    onChange={(v) => form.setData('varies', v)}
                                    label={t(
                                        'The amount varies (usage-based services)',
                                    )}
                                />
                                {d.varies && (
                                    <>
                                        <F
                                            id="c-min"
                                            label={t('Usually from')}
                                            error={errors.amount_min}
                                        >
                                            <AmountInput
                                                id="c-min"
                                                currency={currency}
                                                value={d.amount_min}
                                                onChange={(v) =>
                                                    form.setData(
                                                        'amount_min',
                                                        v,
                                                    )
                                                }
                                                required
                                            />
                                        </F>
                                        <F
                                            id="c-max"
                                            label={t('Usually up to')}
                                            error={errors.amount_max}
                                        >
                                            <AmountInput
                                                id="c-max"
                                                currency={currency}
                                                value={d.amount_max}
                                                onChange={(v) =>
                                                    form.setData(
                                                        'amount_max',
                                                        v,
                                                    )
                                                }
                                                required
                                            />
                                        </F>
                                    </>
                                )}
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle>{t('When')}</CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-4 sm:grid-cols-2">
                                <F id="c-every" label={t('Repeats')}>
                                    <NativeSelect
                                        id="c-every"
                                        value={d.every_months}
                                        onChange={(e) =>
                                            form.setData(
                                                'every_months',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        <option value="1">
                                            {t('Monthly')}
                                        </option>
                                        <option value="3">
                                            {t('Quarterly')}
                                        </option>
                                        <option value="6">
                                            {t('Every six months')}
                                        </option>
                                        <option value="12">
                                            {t('Yearly')}
                                        </option>
                                    </NativeSelect>
                                </F>
                                <F
                                    id="c-next"
                                    label={t('Next date')}
                                    error={errors.next_date}
                                >
                                    <Input
                                        id="c-next"
                                        type="date"
                                        value={d.next_date}
                                        onChange={(e) =>
                                            form.setData(
                                                'next_date',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    />
                                </F>
                                <F
                                    id="c-grace"
                                    label={
                                        income
                                            ? t('Days we wait after the date')
                                            : t(
                                                  'Days they wait before blocking',
                                              )
                                    }
                                    error={errors.grace_days}
                                >
                                    <Input
                                        id="c-grace"
                                        type="number"
                                        min={0}
                                        max={90}
                                        value={d.grace_days}
                                        onChange={(e) =>
                                            form.setData(
                                                'grace_days',
                                                e.target.value,
                                            )
                                        }
                                        required
                                    />
                                </F>
                                <F
                                    id="c-end"
                                    label={t('Until (optional)')}
                                    error={errors.end_date}
                                >
                                    <Input
                                        id="c-end"
                                        type="date"
                                        value={d.end_date}
                                        onChange={(e) =>
                                            form.setData(
                                                'end_date',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </F>
                                <F
                                    id="c-renews"
                                    label={t('Renews on (optional)')}
                                    error={errors.renews_on}
                                >
                                    <Input
                                        id="c-renews"
                                        type="date"
                                        value={d.renews_on}
                                        onChange={(e) =>
                                            form.setData(
                                                'renews_on',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </F>
                                {d.renews_on && (
                                    <>
                                        <F
                                            id="c-notice"
                                            label={t(
                                                'Days of notice to cancel',
                                            )}
                                            error={errors.notice_days}
                                        >
                                            <Input
                                                id="c-notice"
                                                type="number"
                                                min={0}
                                                max={730}
                                                value={d.notice_days}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'notice_days',
                                                        e.target.value,
                                                    )
                                                }
                                            />
                                        </F>
                                        <Check
                                            checked={d.auto_renew}
                                            onChange={(v) =>
                                                form.setData('auto_renew', v)
                                            }
                                            label={t(
                                                'Renews by itself unless cancelled',
                                            )}
                                        />
                                    </>
                                )}
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle>{t('Who and what else')}</CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-4 sm:grid-cols-2">
                                <div className="sm:col-span-2">
                                    <F
                                        id="c-people"
                                        label={t('Looked after by')}
                                        error={errors.responsible_ids}
                                    >
                                        <Combobox
                                            id="c-people"
                                            value=""
                                            placeholder={t('Add a person')}
                                            onChange={(v) =>
                                                v &&
                                                form.setData(
                                                    'responsible_ids',
                                                    [
                                                        ...d.responsible_ids,
                                                        Number(v),
                                                    ],
                                                )
                                            }
                                            options={options.users
                                                .filter(
                                                    (u) =>
                                                        !d.responsible_ids.includes(
                                                            u.id,
                                                        ),
                                                )
                                                .map((u) => ({
                                                    value: String(u.id),
                                                    label: u.name,
                                                }))}
                                        />
                                        <div className="flex flex-wrap gap-1">
                                            {d.responsible_ids.map((id) => {
                                                const name =
                                                    options.users.find(
                                                        (u) => u.id === id,
                                                    )?.name ?? '';

                                                return (
                                                    <Badge
                                                        key={id}
                                                        variant="secondary"
                                                    >
                                                        {name}
                                                        <button
                                                            type="button"
                                                            className="inline-flex items-center justify-center pointer-coarse:size-10"
                                                            aria-label={t(
                                                                'Remove :name',
                                                                { name },
                                                            )}
                                                            onClick={() =>
                                                                form.setData(
                                                                    'responsible_ids',
                                                                    d.responsible_ids.filter(
                                                                        (x) =>
                                                                            x !==
                                                                            id,
                                                                    ),
                                                                )
                                                            }
                                                        >
                                                            <X className="size-3" />
                                                        </button>
                                                    </Badge>
                                                );
                                            })}
                                        </div>
                                    </F>
                                </div>
                                {contracts.length > 0 && (
                                    <F
                                        id="c-contract"
                                        label={t('Contract (optional)')}
                                        error={errors.counterparty_document_id}
                                    >
                                        <Combobox
                                            id="c-contract"
                                            value={d.counterparty_document_id}
                                            clearable
                                            clearLabel={t('No contract')}
                                            placeholder={t('Choose a document')}
                                            onChange={(v) =>
                                                form.setData(
                                                    'counterparty_document_id',
                                                    v,
                                                )
                                            }
                                            options={contracts.map((x) => ({
                                                value: String(x.id),
                                                label: x.name,
                                            }))}
                                        />
                                    </F>
                                )}
                                <div className="sm:col-span-2">
                                    <F
                                        id="c-notes"
                                        label={t('Notes')}
                                        error={errors.notes}
                                    >
                                        <Textarea
                                            id="c-notes"
                                            rows={2}
                                            maxLength={2000}
                                            value={d.notes}
                                            onChange={(e) =>
                                                form.setData(
                                                    'notes',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </F>
                                </div>
                                <div className="grid gap-3 sm:col-span-2">
                                    <Check
                                        checked={d.is_active}
                                        onChange={(v) =>
                                            form.setData('is_active', v)
                                        }
                                        label={t('Active')}
                                    />
                                    {!foreign && (
                                        <Check
                                            checked={d.creates_drafts}
                                            onChange={(v) =>
                                                form.setData(
                                                    'creates_drafts',
                                                    v,
                                                )
                                            }
                                            label={t(
                                                'Draft a transaction on each date (leave off when the bank import brings the payment)',
                                            )}
                                        />
                                    )}
                                    <InputError
                                        message={errors.creates_drafts}
                                    />
                                </div>
                            </CardContent>
                        </Card>
                    </>
                )}

                <div className="flex gap-2">
                    <Button
                        type="submit"
                        disabled={form.processing || !d.entity_id}
                    >
                        {t('Save')}
                    </Button>
                    <Button variant="ghost" asChild>
                        <Link href={commitments.index()}>{t('Cancel')}</Link>
                    </Button>
                </div>
            </form>
        </>
    );
}

function F({
    id,
    label,
    error,
    children,
}: {
    id: string;
    label: string;
    error?: string;
    children: ReactNode;
}) {
    return (
        <div className="grid content-start gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            <InputError message={error} />
        </div>
    );
}

function Check({
    checked,
    onChange,
    label,
}: {
    checked: boolean;
    onChange: (checked: boolean) => void;
    label: string;
}) {
    return (
        <label className="flex items-center gap-2 text-sm sm:col-span-2">
            <Checkbox
                checked={checked}
                onCheckedChange={(v) => onChange(v === true)}
            />
            {label}
        </label>
    );
}

CommitmentForm.layout = {
    breadcrumbs: [{ title: 'Commitments', href: commitments.index() }],
};
