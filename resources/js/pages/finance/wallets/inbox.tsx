import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { action as act } from '@/lib/action';
import { Money } from '@/components/money';
import {
    ArrowDownLeft,
    Ban,
    ArrowUpRight,
    ExternalLink,
    RotateCcw,
} from 'lucide-react';
import { useEffect, useState, type FormEvent } from 'react';
import { ConfirmButton } from '@/components/admin/confirm-button';
import { PageHeader } from '@/components/admin/page-header';
import { FilterBar } from '@/components/filter-bar';
import { Pagination } from '@/components/admin/pagination';
import {
    LinePaymentAction,
    LinePaymentNote,
    type LinePayment,
} from '@/components/finance/line-payment';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { shortAddress } from '@/lib/crypto';
import { formatDateTime } from '@/lib/format';
import { formatDate } from '@/lib/intl';
import { formatAmount } from '@/lib/money';
import transactions from '@/routes/finance/transactions';
import wallets from '@/routes/finance/wallets';
import type { Paginated } from '@/types';
import {
    CategoryPicker,
    CounterpartyPicker,
} from '@/components/finance/pickers';
import { Combobox } from '@/components/ui/combobox';

type Item = {
    id: number;
    wallet: {
        id: number;
        label: string;
        entityId: number;
        entity: string;
        chain: string;
    };
    hash: string;
    explorerUrl: string | null;
    occurredAt: string;
    direction: 'in' | 'out' | 'self';
    counterparty: string;
    amount: string;
    currency: string;
    fee: string | null;
    feeCurrency: string | null;
    feeOnly: boolean;
    smallFee: boolean;
    dust: boolean;
    status: string;
    entry: { id: number; number: string | null; status: string } | null;
    rule: string | null;
    canResolve: boolean;
    /** The expected payment it pays. */
    payment: LinePayment | null;
};

type Options = {
    expenseCategories: { id: number; entityId: number; label: string }[];
    incomeCategories: { id: number; entityId: number; label: string }[];
    counterparties: { id: number; name: string }[];
    moneyAccounts: {
        id: number;
        entityId: number;
        entity: string;
        name: string;
        currency: string;
    }[];
};

type Props = {
    items: Paginated<Item>;
    filters: {
        status: string;
        wallet: number | null;
        sort: string;
        currency: string | null;
    };
    currencies: string[];
    wallets: { id: number; label: string; chain: string }[];
    options: Options;
    dustCount: number;
};

export default function WalletInbox({
    items,
    filters,
    currencies,
    wallets: walletList,
    options,
    dustCount,
}: Props) {
    const { t, locale } = useTrans();
    const [selected, setSelected] = useState<number[]>([]);
    const errors = usePage().props.errors as Record<string, string>;

    const apply = (next: Partial<Props['filters']>) =>
        router.get(
            wallets.inbox().url,
            Object.fromEntries(
                Object.entries({ ...filters, ...next }).filter(
                    ([, v]) => v !== null && v !== '',
                ),
            ),
            { preserveState: true, replace: true },
        );

    const bulk = (action: 'ignore' | 'fee') =>
        act.post(
            wallets.inbox.bulk.url(),
            { action, ids: selected },
            { preserveScroll: true, onSuccess: () => setSelected([]) },
        );

    const pending = filters.status === 'pending';

    return (
        <>
            <Head title={t('Wallet inbox')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Wallet inbox')}
                    description={t(
                        'Imported on-chain transfers. Categorise each one to put it in the books.',
                    )}
                    actions={
                        dustCount > 0 && (
                            <ConfirmButton
                                variant="outline"
                                tone="positive"
                                title={t('Ignore :n dust transfers?', {
                                    n: String(dustCount),
                                })}
                                description={t(
                                    'Incoming amounts worth only cents, usually sent to plant look-alike addresses in your history. They are marked as ignored, nothing is booked; you can reopen any of them later.',
                                )}
                                confirmLabel={t('Ignore')}
                                onConfirm={() =>
                                    act.post(
                                        wallets.inbox.bulk.url(),
                                        {
                                            action: 'dust',
                                            wallet: filters.wallet,
                                        },
                                        {
                                            preserveScroll: true,
                                            onSuccess: () => setSelected([]),
                                        },
                                    )
                                }
                            >
                                <Ban />
                                {t('Ignore all dust (:n)', {
                                    n: String(dustCount),
                                })}
                            </ConfirmButton>
                        )
                    }
                />

                <div className="flex flex-wrap items-center gap-2">
                    <NativeSelect
                        aria-label={t('Status')}
                        className="w-44"
                        value={filters.status}
                        onChange={(e) => apply({ status: e.target.value })}
                    >
                        <option value="pending">{t('To categorise')}</option>
                        <option value="categorised">{t('Booked')}</option>
                        <option value="ignored">{t('Ignored')}</option>
                    </NativeSelect>
                    <FilterBar
                        count={
                            [filters.wallet, filters.currency].filter(Boolean)
                                .length
                        }
                    >
                        <NativeSelect
                            aria-label={t('Wallet')}
                            className="w-56"
                            value={filters.wallet ?? ''}
                            onChange={(e) =>
                                apply({
                                    wallet: e.target.value
                                        ? Number(e.target.value)
                                        : null,
                                })
                            }
                        >
                            <option value="">{t('All wallets')}</option>
                            {walletList.map((w) => (
                                <option key={w.id} value={w.id}>
                                    {w.label} · {w.chain}
                                </option>
                            ))}
                        </NativeSelect>
                        <NativeSelect
                            aria-label={t('Currency')}
                            className="w-36"
                            value={filters.currency ?? ''}
                            onChange={(e) =>
                                apply({ currency: e.target.value || null })
                            }
                        >
                            <option value="">{t('All currencies')}</option>
                            {currencies.map((c) => (
                                <option key={c} value={c}>
                                    {c}
                                </option>
                            ))}
                        </NativeSelect>
                        <NativeSelect
                            aria-label={t('Sort')}
                            className="w-44"
                            value={filters.sort}
                            onChange={(e) => apply({ sort: e.target.value })}
                        >
                            <option value="newest">{t('Newest first')}</option>
                            <option value="oldest">{t('Oldest first')}</option>
                            <option value="largest">
                                {t('Largest amount')}
                            </option>
                            <option value="smallest">
                                {t('Smallest amount')}
                            </option>
                        </NativeSelect>
                    </FilterBar>
                    {pending && selected.length > 0 && (
                        <>
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => bulk('fee')}
                            >
                                {t('Book selected fees')}
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => bulk('ignore')}
                            >
                                {t('Ignore selected')}
                            </Button>
                        </>
                    )}
                </div>
                <InputError message={errors.action} />

                <div className="surface">
                    <Table phone="lines">
                        <TableHeader>
                            <TableRow>
                                {pending && <TableHead className="w-8" />}
                                <TableHead>{t('When')}</TableHead>
                                <TableHead>{t('Wallet')}</TableHead>
                                <TableHead>{t('Counterparty')}</TableHead>
                                <TableHead className="text-right">
                                    {t('Amount')}
                                </TableHead>
                                <TableHead className="w-40" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {items.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={6}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {pending
                                            ? t('Nothing to categorise.')
                                            : t('Nothing here.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {items.data.map((item) => (
                                <TableRow key={item.id}>
                                    {pending && (
                                        <TableCell phone="select">
                                            <Checkbox
                                                aria-label={t('Select')}
                                                checked={selected.includes(
                                                    item.id,
                                                )}
                                                onCheckedChange={(v) =>
                                                    setSelected((s) =>
                                                        v === true
                                                            ? [...s, item.id]
                                                            : s.filter(
                                                                  (x) =>
                                                                      x !==
                                                                      item.id,
                                                              ),
                                                    )
                                                }
                                            />
                                        </TableCell>
                                    )}
                                    <TableCell
                                        phone="detail"
                                        className="text-xs whitespace-nowrap tabular-nums"
                                    >
                                        {formatDateTime(
                                            item.occurredAt,
                                            locale,
                                        )}
                                        <div>
                                            {item.explorerUrl ? (
                                                <a
                                                    href={item.explorerUrl}
                                                    target="_blank"
                                                    rel="noreferrer noopener"
                                                    className="inline-flex items-center gap-1 font-mono text-muted-foreground hover:underline"
                                                >
                                                    {shortAddress(item.hash)}
                                                    <ExternalLink className="size-3" />
                                                </a>
                                            ) : (
                                                <span className="font-mono text-muted-foreground">
                                                    {shortAddress(item.hash)}
                                                </span>
                                            )}
                                        </div>
                                    </TableCell>
                                    <TableCell phone="detail">
                                        {item.wallet.label}
                                        <div className="text-xs text-muted-foreground">
                                            {item.wallet.entity} ·{' '}
                                            {item.wallet.chain}
                                        </div>
                                    </TableCell>
                                    <TableCell phone="title">
                                        <span className="inline-flex items-center gap-1">
                                            {item.direction === 'in' ? (
                                                <ArrowDownLeft className="size-4 text-positive" />
                                            ) : (
                                                <ArrowUpRight className="size-4 text-negative" />
                                            )}
                                            <span
                                                className="font-mono text-xs"
                                                title={item.counterparty}
                                            >
                                                {shortAddress(
                                                    item.counterparty,
                                                    8,
                                                    6,
                                                )}
                                            </span>
                                        </span>
                                        {item.rule && (
                                            <div className="text-xs text-muted-foreground">
                                                {t('Rule: :name', {
                                                    name: item.rule,
                                                })}
                                            </div>
                                        )}
                                        {item.payment && (
                                            <LinePaymentNote
                                                payment={item.payment}
                                            />
                                        )}
                                    </TableCell>
                                    <TableCell
                                        phone="amount"
                                        className="text-right whitespace-nowrap tabular-nums"
                                    >
                                        {item.feeOnly ? (
                                            <Badge variant="outline">
                                                {t('Fee only')}
                                            </Badge>
                                        ) : (
                                            <span
                                                className={
                                                    item.direction === 'in'
                                                        ? 'text-positive'
                                                        : ''
                                                }
                                            >
                                                {item.direction === 'in'
                                                    ? '+'
                                                    : '−'}
                                                <Money
                                                    value={item.amount}
                                                    currency={item.currency}
                                                />
                                            </span>
                                        )}
                                        {item.fee && (
                                            <div className="text-xs text-muted-foreground">
                                                {t('fee :fee', {
                                                    fee: formatAmount(
                                                        item.fee,
                                                        item.feeCurrency,
                                                        locale,
                                                    ),
                                                })}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell
                                        phone="actions"
                                        className="text-right"
                                    >
                                        {item.status === 'pending' &&
                                            item.canResolve && (
                                                <div className="flex items-center justify-end gap-2">
                                                    {item.payment && (
                                                        <LinePaymentAction
                                                            payment={
                                                                item.payment
                                                            }
                                                            book={{
                                                                url: wallets.inbox.categorise.url(
                                                                    item.id,
                                                                ),
                                                                data: {
                                                                    action:
                                                                        item.direction ===
                                                                        'in'
                                                                            ? 'income'
                                                                            : 'expense',
                                                                    category_id:
                                                                        item
                                                                            .payment
                                                                            .categoryId,
                                                                    counterparty_id:
                                                                        item
                                                                            .payment
                                                                            .counterpartyId,
                                                                    description:
                                                                        item
                                                                            .payment
                                                                            .name,
                                                                    post: true,
                                                                },
                                                            }}
                                                            match={{
                                                                url: wallets.inbox.categorise.url(
                                                                    item.id,
                                                                ),
                                                                data: {
                                                                    action: 'link',
                                                                    journal_entry_id:
                                                                        item
                                                                            .payment
                                                                            .entryId,
                                                                },
                                                            }}
                                                        />
                                                    )}
                                                    {item.dust && (
                                                        <Button
                                                            size="sm"
                                                            variant="outline"
                                                            title={t(
                                                                'Dust: ignore it, nothing is booked',
                                                            )}
                                                            onClick={() =>
                                                                act.post(
                                                                    wallets.inbox.categorise.url(
                                                                        item.id,
                                                                    ),
                                                                    {
                                                                        action: 'ignore',
                                                                    },
                                                                    {
                                                                        preserveScroll: true,
                                                                    },
                                                                )
                                                            }
                                                        >
                                                            <Ban />
                                                            {t('Spam')}
                                                        </Button>
                                                    )}
                                                    {item.smallFee && (
                                                        <Button
                                                            size="sm"
                                                            variant="outline"
                                                            title={t(
                                                                'Book to Network fees and post',
                                                            )}
                                                            onClick={() =>
                                                                act.post(
                                                                    wallets.inbox.categorise.url(
                                                                        item.id,
                                                                    ),
                                                                    {
                                                                        action: 'fee',
                                                                        post: true,
                                                                    },
                                                                    {
                                                                        preserveScroll: true,
                                                                    },
                                                                )
                                                            }
                                                        >
                                                            {t('Network fee')}
                                                        </Button>
                                                    )}
                                                    <CategoriseDialog
                                                        item={item}
                                                        options={options}
                                                    />
                                                </div>
                                            )}
                                        {item.status !== 'pending' && (
                                            <div className="flex items-center justify-end gap-2">
                                                {item.entry && (
                                                    <Link
                                                        href={transactions.show(
                                                            item.entry.id,
                                                        )}
                                                        className="font-mono text-xs hover:underline"
                                                    >
                                                        {item.entry.number ??
                                                            t('draft')}
                                                    </Link>
                                                )}
                                                {item.canResolve && (
                                                    <Button
                                                        variant="ghost"
                                                        size="icon"
                                                        aria-label={t('Reopen')}
                                                        onClick={() =>
                                                            act.post(
                                                                wallets.inbox.reopen.url(
                                                                    item.id,
                                                                ),
                                                                {},
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        <RotateCcw />
                                                    </Button>
                                                )}
                                            </div>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
                <Pagination page={items} />
            </div>
        </>
    );
}

type LinkCandidate = {
    id: number;
    number: string | null;
    date: string;
    description: string;
    type: string;
    draft: boolean;
};

type Action =
    | 'expense'
    | 'income'
    | 'fee'
    | 'transfer'
    | 'intercompany'
    | 'link'
    | 'ignore';

function CategoriseDialog({ item, options }: { item: Item; options: Options }) {
    const { t, locale } = useTrans();
    const [open, setOpen] = useState(false);
    const selfOrFee = item.feeOnly || item.direction === 'self';
    const defaultAction: Action =
        selfOrFee || item.smallFee
            ? 'fee'
            : item.direction === 'in'
              ? 'income'
              : 'expense';
    const form = useForm({
        action: defaultAction as Action,
        category_id: '',
        counterparty_id: '',
        money_account_id: '',
        journal_entry_id: '',
        amount_other: '',
        rate: '',
        rate_other: '',
        description: '',
        post: true,
    });
    const errors = form.errors as Record<string, string | undefined>;

    // "Already booked": entries that move exactly this transfer, closest first.
    const [linkable, setLinkable] = useState<LinkCandidate[] | null>(null);
    const linking = open && form.data.action === 'link';
    useEffect(() => {
        if (!linking || linkable !== null) {
            return;
        }
        fetch(wallets.inbox.linkCandidates.url(item.id), {
            headers: { Accept: 'application/json' },
        })
            .then((r) => (r.ok ? r.json() : []))
            .then(setLinkable)
            .catch(() => setLinkable([]));
    }, [linking, linkable, item.id]);

    const actions: { value: Action; label: string; show: boolean }[] = [
        {
            value: 'expense',
            label: t('Expense'),
            show: !selfOrFee && item.direction === 'out',
        },
        {
            value: 'income',
            label: t('Income'),
            show: !selfOrFee && item.direction === 'in',
        },
        {
            value: 'fee',
            label: t('Network fee'),
            show: selfOrFee || item.direction === 'out',
        },
        {
            value: 'transfer',
            label: t('Transfer between own accounts'),
            show: !selfOrFee,
        },
        {
            value: 'intercompany',
            label: t('Intercompany transfer'),
            show: !selfOrFee && item.direction === 'out',
        },
        {
            value: 'link',
            label: t('Already booked (link to an entry)'),
            show: true,
        },
        {
            value: 'ignore',
            label: t('Ignore (spam, dust, not ours)'),
            show: true,
        },
    ];

    const sameEntity = options.moneyAccounts.filter(
        (m) => m.entityId === item.wallet.entityId,
    );
    const otherEntities = options.moneyAccounts.filter(
        (m) => m.entityId !== item.wallet.entityId,
    );
    const categories = (
        form.data.action === 'income'
            ? options.incomeCategories
            : options.expenseCategories
    ).filter((c) => c.entityId === item.wallet.entityId);
    const target = options.moneyAccounts.find(
        (m) => String(m.id) === form.data.money_account_id,
    );

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) =>
            Object.fromEntries(
                Object.entries(d).map(([k, v]) => [k, v === '' ? null : v]),
            ),
        );
        form.post(wallets.inbox.categorise.url(item.id), {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button size="sm">{t('Categorise')}</Button>
            </DialogTrigger>
            <DialogContent className="sm:max-w-lg">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>{t('Categorise transfer')}</DialogTitle>
                        <DialogDescription>
                            {item.feeOnly
                                ? t('Network fee of :fee', {
                                      fee: `${item.fee} ${item.feeCurrency}`,
                                  })
                                : `${item.direction === 'in' ? '+' : '−'}${item.amount} ${item.currency}`}
                            {item.fee && !item.feeOnly
                                ? ` · ${t('fee :fee', { fee: `${item.fee} ${item.feeCurrency}` })}`
                                : ''}
                        </DialogDescription>
                    </DialogHeader>

                    <div className="grid gap-2">
                        <Label htmlFor={`action-${item.id}`}>
                            {t('What is it?')}
                        </Label>
                        <NativeSelect
                            id={`action-${item.id}`}
                            value={form.data.action}
                            onChange={(e) =>
                                form.setData('action', e.target.value as Action)
                            }
                        >
                            {actions
                                .filter((a) => a.show)
                                .map((a) => (
                                    <option key={a.value} value={a.value}>
                                        {a.label}
                                    </option>
                                ))}
                        </NativeSelect>
                    </div>

                    {(form.data.action === 'expense' ||
                        form.data.action === 'income') && (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor={`cat-${item.id}`}>
                                    {t('Category')}
                                </Label>
                                <CategoryPicker
                                    id={`cat-${item.id}`}
                                    categories={categories}
                                    value={form.data.category_id}
                                    onChange={(v) =>
                                        form.setData('category_id', v)
                                    }
                                />
                                <InputError message={errors.category_id} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor={`cp-${item.id}`}>
                                    {t('Counterparty')}
                                </Label>
                                <CounterpartyPicker
                                    id={`cp-${item.id}`}
                                    counterparties={options.counterparties}
                                    value={form.data.counterparty_id}
                                    onChange={(v) =>
                                        form.setData('counterparty_id', v)
                                    }
                                />
                            </div>
                        </>
                    )}

                    {(form.data.action === 'transfer' ||
                        form.data.action === 'intercompany') && (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor={`ma-${item.id}`}>
                                    {item.direction === 'in' &&
                                    form.data.action === 'transfer'
                                        ? t('From account')
                                        : t('To account')}
                                </Label>
                                <Combobox
                                    id={`ma-${item.id}`}
                                    value={form.data.money_account_id}
                                    onChange={(v) =>
                                        form.setData('money_account_id', v)
                                    }
                                    placeholder={t('Choose an account')}
                                    options={(form.data.action === 'transfer'
                                        ? sameEntity
                                        : otherEntities
                                    ).map((m) => ({
                                        value: String(m.id),
                                        label: m.name,
                                        hint: `${m.entity} · ${m.currency}`,
                                    }))}
                                />
                                <InputError message={errors.money_account_id} />
                            </div>
                            {target && target.currency !== item.currency && (
                                <>
                                    <div className="grid gap-2">
                                        <Label htmlFor={`ao-${item.id}`}>
                                            {t(
                                                'Amount on the other side, :currency',
                                                { currency: target.currency },
                                            )}
                                        </Label>
                                        <Input
                                            id={`ao-${item.id}`}
                                            inputMode="decimal"
                                            value={form.data.amount_other}
                                            onChange={(e) =>
                                                form.setData(
                                                    'amount_other',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={errors.amount_other}
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor={`ro-${item.id}`}>
                                            {t(
                                                'Rate for :currency (empty = stored rate)',
                                                { currency: target.currency },
                                            )}
                                        </Label>
                                        <Input
                                            id={`ro-${item.id}`}
                                            inputMode="decimal"
                                            value={form.data.rate_other}
                                            onChange={(e) =>
                                                form.setData(
                                                    'rate_other',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={errors.rate_other}
                                        />
                                    </div>
                                </>
                            )}
                        </>
                    )}

                    {form.data.action === 'link' && (
                        <div className="grid gap-2">
                            <Label htmlFor={`je-${item.id}`}>
                                {t('Entry')}
                            </Label>
                            <Combobox
                                id={`je-${item.id}`}
                                value={form.data.journal_entry_id}
                                onChange={(v) =>
                                    form.setData('journal_entry_id', v)
                                }
                                disabled={linkable === null}
                                placeholder={
                                    linkable === null
                                        ? t('Loading…')
                                        : t('Choose an entry')
                                }
                                searchPlaceholder={t(
                                    'Search number, description or date',
                                )}
                                options={(linkable ?? []).map((c) => ({
                                    value: String(c.id),
                                    label: `${formatDate(c.date, locale)} · ${c.description}`,
                                    hint: c.draft
                                        ? t('Draft')
                                        : (c.number ?? undefined),
                                }))}
                            />
                            {linkable !== null && linkable.length === 0 ? (
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'No entry moves exactly this amount through this wallet. Record it here instead, or fix the entry first.',
                                    )}
                                </p>
                            ) : (
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'Only entries that move exactly this amount through this wallet. A draft is posted when you link it.',
                                    )}
                                </p>
                            )}
                            <InputError message={errors.journal_entry_id} />
                        </div>
                    )}

                    {!['ignore', 'link'].includes(form.data.action) && (
                        <>
                            <div className="grid gap-2">
                                <Label htmlFor={`desc-${item.id}`}>
                                    {t('Description')}
                                </Label>
                                <Textarea
                                    rows={2}
                                    id={`desc-${item.id}`}
                                    value={form.data.description}
                                    onChange={(e) =>
                                        form.setData(
                                            'description',
                                            e.target.value,
                                        )
                                    }
                                    placeholder={t('Optional')}
                                    maxLength={500}
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor={`rate-${item.id}`}>
                                    {t('Rate (empty = stored rate)')}
                                </Label>
                                <Input
                                    id={`rate-${item.id}`}
                                    inputMode="decimal"
                                    value={form.data.rate}
                                    onChange={(e) =>
                                        form.setData('rate', e.target.value)
                                    }
                                />
                                <InputError message={errors.rate} />
                            </div>
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={form.data.post}
                                    onCheckedChange={(v) =>
                                        form.setData('post', v === true)
                                    }
                                />
                                {t('Post immediately')}
                            </label>
                        </>
                    )}

                    <InputError
                        message={errors.action ?? errors.lines ?? errors.date}
                    />
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {t('Save')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

WalletInbox.layout = {
    breadcrumbs: [{ title: 'Wallet inbox', href: wallets.inbox() }],
};
