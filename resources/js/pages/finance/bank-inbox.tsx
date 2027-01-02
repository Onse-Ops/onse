import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Money } from '@/components/money';
import { Lightbulb, Split, Trash2, TriangleAlert, Upload } from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { AutoPost } from '@/components/finance/auto-post';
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
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { Textarea } from '@/components/ui/textarea';
import { useTrans } from '@/hooks/use-trans';
import { formatDate } from '@/lib/intl';
import { splitLeft } from '@/lib/split-math';
import { action } from '@/lib/action';
import { moneyInCategories } from '@/lib/money-in-categories';
import bankInbox from '@/routes/finance/bank-inbox';
import bankRules from '@/routes/finance/bank-rules';
import transactions from '@/routes/finance/transactions';
import type { Paginated } from '@/types';
import {
    AmountInput,
    CategoryPicker,
    CounterpartyPicker,
    MoneyAccountPicker,
} from '@/components/finance/pickers';

type Row = {
    id: number;
    date: string;
    amount: string;
    currency: string;
    account: string;
    accountId: number;
    entityId: number;
    entity: string;
    description: string | null;
    reference: string | null;
    counterparty: string | null;
    status: string;
    entry: { id: number; number: string | null } | null;
    canBook: boolean;
    /** The expected payment it pays. */
    payment: LinePayment | null;
    /** How most earlier lines of the same payee were booked. */
    suggestion: Suggestion | null;
    /** What a rule made from it would look for. */
    ruleText: string;
    /** The rule that booked it by itself. */
    byRule: string | null;
};

type Suggestion = {
    categoryId: number;
    category: string;
    counterpartyId: number | null;
    counterparty: string | null;
    count: number;
    of: number;
    refund: boolean;
    /** The words of the rule it comes from. */
    rule: string | null;
    /** That rule books by itself. */
    ruleAuto: boolean;
};

type Category = { id: number; entityId: number; label: string; type: string };

type Mapping = Record<string, string | number | boolean | null>;

type Props = {
    rows: Paginated<Row>;
    status: string;
    importAccounts: {
        id: number;
        name: string;
        entity: string;
        currency: string;
        mapping: Mapping | null;
    }[];
    expenseCategories: Category[];
    incomeCategories: Category[];
    counterparties: { id: number; name: string }[];
    moneyAccounts: MoneyAccountOption[];
};

type MoneyAccountOption = {
    id: number;
    entityId: number;
    name: string;
    currency: string;
};

export default function BankInbox({
    rows,
    status,
    importAccounts,
    expenseCategories,
    incomeCategories,
    counterparties,
    moneyAccounts,
}: Props) {
    const { t, locale } = useTrans();
    const page = usePage();
    const errors = page.props.errors as Record<string, string>;
    const notBooked = (page.flash.notBooked ?? {}) as Record<string, string>;
    const categoriesFor = (out: boolean, entityId: number) =>
        (out
            ? expenseCategories
            : moneyInCategories(incomeCategories, expenseCategories)
        ).filter((c) => c.entityId === entityId);
    const [picked, setPicked] = useState<number[]>([]);
    const selectable = rows.data.filter(canBookWithOthers);
    const selected = selectable.filter((r) => picked.includes(r.id));
    const labels: Record<string, string> = {
        pending: t('To book'),
        duplicate: t('Possible duplicates'),
        booked: t('Booked'),
        ignored: t('Ignored'),
    };

    return (
        <>
            <Head title={t('Bank inbox')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Bank inbox')}
                    description={t(
                        'Import bank statements (CSV) and book each line.',
                    )}
                    actions={
                        importAccounts.length > 0 && (
                            <>
                                <Button variant="outline" asChild>
                                    <Link href={bankRules.index()}>
                                        {t('Bank rules')}
                                    </Link>
                                </Button>
                                <ImportDialog accounts={importAccounts} />
                            </>
                        )
                    }
                />
                <ToggleGroup
                    type="single"
                    variant="outline"
                    value={status}
                    onValueChange={(v) =>
                        v &&
                        router.get(
                            bankInbox.index().url,
                            { status: v },
                            { preserveState: true, replace: true },
                        )
                    }
                >
                    {Object.entries(labels).map(([k, l]) => (
                        <ToggleGroupItem key={k} value={k}>
                            {l}
                        </ToggleGroupItem>
                    ))}
                </ToggleGroup>
                <InputError
                    message={
                        errors.row ??
                        errors.journal_entry_id ??
                        errors.category_id ??
                        errors.confirm_duplicate ??
                        errors.post ??
                        errors.date
                    }
                />
                {selected.length > 0 && (
                    <BookMany
                        rows={selected}
                        categoriesFor={categoriesFor}
                        onDone={() => setPicked([])}
                    />
                )}
                <div className="surface">
                    <Table phone="lines">
                        <TableHeader>
                            <TableRow>
                                {selectable.length > 0 && (
                                    <TableHead phone="select" className="w-8">
                                        <label className="flex items-center gap-4 font-normal">
                                            <Checkbox
                                                aria-label={t('Select all')}
                                                checked={
                                                    selected.length ===
                                                    selectable.length
                                                        ? true
                                                        : selected.length > 0
                                                          ? 'indeterminate'
                                                          : false
                                                }
                                                onCheckedChange={(v) =>
                                                    setPicked(
                                                        v === true
                                                            ? selectable.map(
                                                                  (r) => r.id,
                                                              )
                                                            : [],
                                                    )
                                                }
                                            />
                                            <span
                                                className="hidden phone:inline"
                                                aria-hidden
                                            >
                                                {t('Select all')}
                                            </span>
                                        </label>
                                    </TableHead>
                                )}
                                <TableHead>{t('Date')}</TableHead>
                                <TableHead>{t('Description')}</TableHead>
                                <TableHead>{t('Account')}</TableHead>
                                <TableHead className="text-right">
                                    {t('Amount')}
                                </TableHead>
                                <TableHead className="w-56" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={6}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('Nothing here.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {rows.data.map((r) => (
                                <TableRow key={r.id}>
                                    {selectable.length > 0 && (
                                        <TableCell phone="select">
                                            {canBookWithOthers(r) && (
                                                <Checkbox
                                                    aria-label={t(
                                                        'Select :name',
                                                        {
                                                            name:
                                                                r.description ??
                                                                r.counterparty ??
                                                                r.date,
                                                        },
                                                    )}
                                                    checked={picked.includes(
                                                        r.id,
                                                    )}
                                                    onCheckedChange={(v) =>
                                                        setPicked((p) =>
                                                            v === true
                                                                ? [...p, r.id]
                                                                : p.filter(
                                                                      (id) =>
                                                                          id !==
                                                                          r.id,
                                                                  ),
                                                        )
                                                    }
                                                />
                                            )}
                                        </TableCell>
                                    )}
                                    <TableCell
                                        phone="detail"
                                        className="whitespace-nowrap"
                                    >
                                        {formatDate(r.date, locale)}
                                    </TableCell>
                                    <TableCell
                                        phone="title"
                                        className="max-w-md"
                                    >
                                        <div className="flex items-center gap-2 phone:flex-wrap">
                                            <span className="truncate phone:line-clamp-2 phone:whitespace-normal">
                                                {r.description ?? '—'}
                                            </span>
                                            {r.status === 'duplicate' && (
                                                <Badge variant="warning">
                                                    <TriangleAlert />
                                                    {t('Possible duplicate')}
                                                </Badge>
                                            )}
                                        </div>
                                        <div className="text-xs text-muted-foreground">
                                            {r.counterparty}
                                            {r.reference && (
                                                <span
                                                    // Long, and seldom needed on a phone
                                                    // when the line says what it is.
                                                    className={
                                                        r.description &&
                                                        r.counterparty &&
                                                        r.status !== 'duplicate'
                                                            ? 'phone:hidden'
                                                            : undefined
                                                    }
                                                >
                                                    {r.counterparty && ' · '}
                                                    {r.reference}
                                                </span>
                                            )}
                                        </div>
                                        {r.payment && (
                                            <LinePaymentNote
                                                payment={r.payment}
                                            />
                                        )}
                                        {r.suggestion && (
                                            <SuggestionNote
                                                suggestion={r.suggestion}
                                            />
                                        )}
                                        {r.byRule && (
                                            <div className="text-xs text-muted-foreground">
                                                {t(
                                                    'Booked by the rule “:text”',
                                                    { text: r.byRule },
                                                )}
                                            </div>
                                        )}
                                        {notBooked[r.id] && (
                                            <InputError
                                                className="text-xs"
                                                message={notBooked[r.id]}
                                            />
                                        )}
                                    </TableCell>
                                    <TableCell
                                        phone="detail"
                                        className="whitespace-nowrap"
                                    >
                                        {r.account}{' '}
                                        <span className="text-xs text-muted-foreground">
                                            {r.entity}
                                        </span>
                                    </TableCell>
                                    <TableCell
                                        phone="amount"
                                        className={`text-right tabular-nums ${r.amount.startsWith('-') ? '' : 'text-positive'}`}
                                    >
                                        <Money
                                            value={r.amount}
                                            currency={r.currency}
                                            signed={true}
                                        />
                                    </TableCell>
                                    <TableCell
                                        phone="actions"
                                        className="text-right whitespace-nowrap"
                                    >
                                        {r.entry && (
                                            <Link
                                                href={transactions.show(
                                                    r.entry.id,
                                                )}
                                                className="mr-2 text-xs hover:underline"
                                            >
                                                {r.entry.number ?? t('Draft')}
                                            </Link>
                                        )}
                                        {r.canBook &&
                                            (r.status === 'pending' ||
                                                r.status === 'duplicate') && (
                                                <>
                                                    {r.payment &&
                                                        r.status ===
                                                            'pending' && (
                                                            <LinePaymentAction
                                                                payment={
                                                                    r.payment
                                                                }
                                                                book={{
                                                                    url: bankInbox.book.url(
                                                                        r.id,
                                                                    ),
                                                                    data: {
                                                                        category_id:
                                                                            r
                                                                                .payment
                                                                                .categoryId,
                                                                        counterparty_id:
                                                                            r
                                                                                .payment
                                                                                .counterpartyId,
                                                                        description:
                                                                            r
                                                                                .payment
                                                                                .name,
                                                                        post: true,
                                                                    },
                                                                }}
                                                                match={{
                                                                    url: bankInbox.link.url(
                                                                        r.id,
                                                                    ),
                                                                    data: {
                                                                        journal_entry_id:
                                                                            r
                                                                                .payment
                                                                                .entryId,
                                                                    },
                                                                }}
                                                            />
                                                        )}
                                                    <BookDialog
                                                        key={JSON.stringify(
                                                            r.suggestion,
                                                        )}
                                                        row={r}
                                                        categories={categoriesFor(
                                                            isOut(r),
                                                            r.entityId,
                                                        )}
                                                        counterparties={
                                                            counterparties
                                                        }
                                                        otherAccounts={moneyAccounts.filter(
                                                            (m) =>
                                                                m.entityId ===
                                                                    r.entityId &&
                                                                m.id !==
                                                                    r.accountId,
                                                        )}
                                                    />
                                                    <LinkDialog row={r} />
                                                    <Button
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() =>
                                                            router.post(
                                                                bankInbox.ignore.url(
                                                                    r.id,
                                                                ),
                                                                {},
                                                                {
                                                                    preserveScroll: true,
                                                                },
                                                            )
                                                        }
                                                    >
                                                        {t('Ignore')}
                                                    </Button>
                                                </>
                                            )}
                                        {r.canBook &&
                                            (r.status === 'booked' ||
                                                r.status === 'ignored') && (
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() =>
                                                        router.post(
                                                            bankInbox.reopen.url(
                                                                r.id,
                                                            ),
                                                            {},
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    {t('Reopen')}
                                                </Button>
                                            )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
                <Pagination page={rows} />
            </div>
        </>
    );
}

const isOut = (r: Row) => r.amount.startsWith('-');

/**
 * Lines that can be booked together. Not possible duplicates, which need a
 * look each, nor lines that pay something already in the books.
 */
const canBookWithOthers = (r: Row) =>
    r.canBook &&
    r.status === 'pending' &&
    !r.payment?.invoice &&
    (r.payment?.entryId ?? null) === null;

/** What a line would be booked to without asking: its commitment's category, else the suggestion. */
const knownChoice = (r: Row) =>
    r.payment
        ? {
              category_id: r.payment.categoryId,
              counterparty_id: r.payment.counterpartyId,
          }
        : r.suggestion
          ? {
                category_id: r.suggestion.categoryId,
                counterparty_id: r.suggestion.counterpartyId,
            }
          : null;

function SuggestionNote({ suggestion: s }: { suggestion: Suggestion }) {
    const { t } = useTrans();
    const numbers = { n: s.count, of: s.of };

    return (
        <div className="flex items-center gap-1 text-xs text-muted-foreground">
            <Lightbulb className="size-3 shrink-0" />
            <span>
                <span className="text-foreground">
                    {[s.category, s.counterparty].filter(Boolean).join(' · ')}
                </span>
                {' · '}
                {s.rule !== null
                    ? t('by your rule “:text”', { text: s.rule })
                    : s.refund
                      ? t('a refund? Like :n of :of earlier payments', numbers)
                      : t('like :n of :of earlier lines', numbers)}
            </span>
        </div>
    );
}

/** Book the selected lines with what is known about each, or all with one category. */
function BookMany({
    rows,
    categoriesFor,
    onDone,
}: {
    rows: Row[];
    categoriesFor: (out: boolean, entityId: number) => Category[];
    onDone: () => void;
}) {
    const { t } = useTrans();
    const [category, setCategory] = useState('');
    const [post, setPost] = useState(true);
    const [busy, setBusy] = useState(false);
    const known = rows.filter((r) => knownChoice(r) !== null);
    const oneCompany = rows.every((r) => r.entityId === rows[0].entityId);
    const categories = oneCompany
        ? categoriesFor(rows.some(isOut), rows[0].entityId)
        : [];
    const chosen = categories.find((c) => String(c.id) === category) ?? null;
    // Money in goes to a cost only when nothing else is selected, where the
    // list says it is a refund: a receipt caught in "select all" stays out.
    const fitting =
        chosen?.type === 'expense' && rows.some(isOut)
            ? rows.filter(isOut)
            : rows;

    const send = (
        lines: {
            id: number;
            category_id: number;
            counterparty_id: number | null;
        }[],
    ) =>
        action.post(
            bankInbox.bookMany.url(),
            { rows: lines, post },
            {
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: onDone,
            },
        );

    return (
        <div className="flex flex-wrap items-center gap-3 surface p-3">
            <span className="text-sm font-medium">
                {t('Selected: :n', { n: rows.length })}
            </span>
            {known.length > 0 && (
                <Button
                    size="sm"
                    disabled={busy}
                    onClick={() =>
                        send(
                            known.flatMap((r) => {
                                const choice = knownChoice(r);

                                return choice ? [{ id: r.id, ...choice }] : [];
                            }),
                        )
                    }
                >
                    {t('Book as suggested (:n)', { n: known.length })}
                </Button>
            )}
            {oneCompany ? (
                <div className="flex flex-wrap items-center gap-2">
                    <div className="w-64">
                        <CategoryPicker
                            id="many-category"
                            categories={categories}
                            moneyIn={!rows.some(isOut)}
                            value={category}
                            onChange={setCategory}
                        />
                    </div>
                    <Button
                        size="sm"
                        variant="outline"
                        disabled={busy || chosen === null}
                        onClick={() =>
                            chosen !== null &&
                            send(
                                fitting.map((r) => ({
                                    id: r.id,
                                    category_id: chosen.id,
                                    // The payee is known whatever the category.
                                    counterparty_id:
                                        knownChoice(r)?.counterparty_id ?? null,
                                })),
                            )
                        }
                    >
                        {t('Book to this category (:n)', {
                            n: fitting.length,
                        })}
                    </Button>
                </div>
            ) : (
                <span className="text-sm text-muted-foreground">
                    {t(
                        'To book them to one category, select lines of one company.',
                    )}
                </span>
            )}
            <label className="flex items-center gap-2 text-sm">
                <Checkbox
                    checked={post}
                    onCheckedChange={(v) => setPost(v === true)}
                />
                {t('Post now')}
            </label>
            <Button
                size="sm"
                variant="ghost"
                className="ml-auto"
                onClick={onDone}
            >
                {t('Clear selection')}
            </Button>
        </div>
    );
}

function BookDialog({
    row,
    categories,
    counterparties,
    otherAccounts,
}: {
    row: Row;
    categories: Category[];
    counterparties: { id: number; name: string }[];
    otherAccounts: MoneyAccountOption[];
}) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    // A possible duplicate needs a second, explicit "Book anyway".
    const [confirming, setConfirming] = useState(false);
    const out = row.amount.startsWith('-');
    const duplicate = row.status === 'duplicate';
    const form = useForm({
        kind: 'cashflow' as 'cashflow' | 'transfer',
        category_id: String(row.suggestion?.categoryId ?? ''),
        counterparty_id: String(row.suggestion?.counterpartyId ?? ''),
        other_account_id: '',
        amount_other: '',
        rate_other: '',
        /** Empty: the whole line goes to one category. */
        splits: [] as { category_id: string; amount: string }[],
        description: row.description ?? '',
        post: true,
        confirm_duplicate: false,
        always: false,
        rule_text: row.suggestion?.rule ?? row.ruleText,
        rule_auto: row.suggestion?.ruleAuto ?? false,
    });
    const other = otherAccounts.find(
        (a) => String(a.id) === form.data.other_account_id,
    );
    const otherCurrency = other && other.currency !== row.currency;
    const total = row.amount.replace('-', '');
    const splits = form.data.kind === 'cashflow' ? form.data.splits : [];
    const left = splitLeft(
        total,
        splits.map((s) => s.amount),
    );
    const setSplit = (i: number, change: Partial<(typeof splits)[number]>) =>
        form.setData(
            'splits',
            splits.map((s, n) => (n === i ? { ...s, ...change } : s)),
        );
    // Nothing left to divide, but a part is still empty: not done yet.
    const emptyPart = splits.some((s) => !s.amount.trim());
    const partsFit = left === '0' && !emptyPart;
    const canBeRule = form.data.kind === 'cashflow' && splits.length === 0;
    const splitErrors = form.errors as Record<string, string | undefined>;
    const refund =
        !out &&
        splits.length === 0 &&
        categories.some(
            (c) =>
                c.type === 'expense' && String(c.id) === form.data.category_id,
        );

    const send = (confirmDuplicate: boolean) => {
        form.transform(({ always, rule_text, rule_auto, ...d }) => ({
            ...d,
            rule:
                always && canBeRule
                    ? { text: rule_text, auto_post: rule_auto }
                    : null,
            category_id: splits.length > 0 ? null : d.category_id,
            splits: splits.length > 0 ? d.splits : null,
            counterparty_id: d.counterparty_id || null,
            amount_other: d.amount_other || null,
            rate_other: d.rate_other || null,
            confirm_duplicate: confirmDuplicate,
        }));
        form.post(bankInbox.book.url(row.id), {
            preserveScroll: true,
            onSuccess: () => {
                setConfirming(false);
                setOpen(false);
            },
        });
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (duplicate && !confirming) {
            setConfirming(true);

            return;
        }
        send(duplicate);
    };

    return (
        <Dialog
            open={open}
            onOpenChange={(v) => {
                setOpen(v);
                setConfirming(false);
            }}
        >
            <DialogTrigger asChild>
                <Button size="sm" variant={row.payment ? 'ghost' : 'default'}>
                    {row.payment ? t('Book otherwise') : t('Book')}
                </Button>
            </DialogTrigger>
            <DialogContent className="max-h-[90vh] overflow-y-auto">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {form.data.kind === 'transfer'
                                ? out
                                    ? t('Book as transfer out')
                                    : t('Book as transfer in')
                                : out
                                  ? t('Book as expense')
                                  : refund
                                    ? t('Book as refund')
                                    : t('Book as income')}
                        </DialogTitle>
                        {duplicate && (
                            <DialogDescription className="flex items-start gap-2 text-warning">
                                <TriangleAlert className="mt-0.5 size-4 shrink-0" />
                                {t(
                                    'An earlier import already has a line with this date, amount and reference. Book it only if it is a separate payment.',
                                )}
                            </DialogDescription>
                        )}
                    </DialogHeader>
                    {otherAccounts.length > 0 && (
                        <ToggleGroup
                            type="single"
                            variant="outline"
                            value={form.data.kind}
                            onValueChange={(v) =>
                                v &&
                                form.setData(
                                    'kind',
                                    v as 'cashflow' | 'transfer',
                                )
                            }
                        >
                            <ToggleGroupItem value="cashflow">
                                {out ? t('Expense') : t('Income')}
                            </ToggleGroupItem>
                            <ToggleGroupItem value="transfer">
                                {t('Transfer between own accounts')}
                            </ToggleGroupItem>
                        </ToggleGroup>
                    )}
                    {form.data.kind === 'transfer' ? (
                        <>
                            <F
                                id={`other-${row.id}`}
                                label={
                                    out ? t('To account') : t('From account')
                                }
                                error={form.errors.other_account_id}
                            >
                                <MoneyAccountPicker
                                    id={`other-${row.id}`}
                                    accounts={otherAccounts}
                                    value={form.data.other_account_id}
                                    onChange={(v) =>
                                        form.setData('other_account_id', v)
                                    }
                                />
                            </F>
                            {otherCurrency && (
                                <F
                                    id={`amt-${row.id}`}
                                    label={
                                        out
                                            ? t('Amount received')
                                            : t('Amount sent')
                                    }
                                    error={form.errors.amount_other}
                                >
                                    <AmountInput
                                        id={`amt-${row.id}`}
                                        currency={other.currency}
                                        value={form.data.amount_other}
                                        onChange={(v) =>
                                            form.setData('amount_other', v)
                                        }
                                        required
                                    />
                                </F>
                            )}
                        </>
                    ) : (
                        <>
                            {splits.length === 0 ? (
                                <F
                                    id={`cat-${row.id}`}
                                    label={t('Category')}
                                    error={form.errors.category_id}
                                >
                                    <CategoryPicker
                                        id={`cat-${row.id}`}
                                        categories={categories}
                                        moneyIn={!out}
                                        value={form.data.category_id}
                                        onChange={(v) =>
                                            form.setData('category_id', v)
                                        }
                                    />
                                    {row.suggestion && (
                                        <SuggestionNote
                                            suggestion={row.suggestion}
                                        />
                                    )}
                                </F>
                            ) : (
                                <fieldset className="grid min-w-0 gap-2">
                                    <legend className="mb-2 text-sm font-medium">
                                        {t('Parts')}
                                    </legend>
                                    {splits.map((s, i) => (
                                        <div key={i} className="grid gap-1">
                                            <div className="flex items-center gap-2">
                                                <div className="min-w-0 flex-1">
                                                    <CategoryPicker
                                                        id={`part-${row.id}-${i}`}
                                                        categories={categories}
                                                        moneyIn={!out}
                                                        value={s.category_id}
                                                        onChange={(v) =>
                                                            setSplit(i, {
                                                                category_id: v,
                                                            })
                                                        }
                                                    />
                                                </div>
                                                <AmountInput
                                                    className="w-36"
                                                    aria-label={t(
                                                        'Amount of part :n',
                                                        { n: i + 1 },
                                                    )}
                                                    currency={row.currency}
                                                    value={s.amount}
                                                    onChange={(v) =>
                                                        setSplit(i, {
                                                            amount: v,
                                                        })
                                                    }
                                                />
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label={t(
                                                        'Remove part :n',
                                                        { n: i + 1 },
                                                    )}
                                                    onClick={() => {
                                                        const rest =
                                                            splits.filter(
                                                                (_, n) =>
                                                                    n !== i,
                                                            );
                                                        // One part is no split: back to one category.
                                                        form.setData((d) => ({
                                                            ...d,
                                                            splits:
                                                                rest.length > 1
                                                                    ? rest
                                                                    : [],
                                                            category_id:
                                                                rest.length > 1
                                                                    ? d.category_id
                                                                    : rest[0]
                                                                          .category_id,
                                                        }));
                                                    }}
                                                >
                                                    <Trash2 />
                                                </Button>
                                            </div>
                                            <InputError
                                                message={
                                                    splitErrors[
                                                        `splits.${i}.category_id`
                                                    ] ??
                                                    splitErrors[
                                                        `splits.${i}.amount`
                                                    ]
                                                }
                                            />
                                        </div>
                                    ))}
                                    <p
                                        className={`text-sm ${partsFit ? 'text-muted-foreground' : 'text-warning'}`}
                                        role="status"
                                    >
                                        {left === null ||
                                        (left === '0' && emptyPart)
                                            ? t(
                                                  'Each part needs an amount above zero.',
                                              )
                                            : left === '0'
                                              ? t('The parts add up.')
                                              : t(
                                                    'Left to divide: :amount :currency',
                                                    {
                                                        amount: left,
                                                        currency: row.currency,
                                                    },
                                                )}
                                    </p>
                                    <InputError message={splitErrors.splits} />
                                </fieldset>
                            )}
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                className="justify-self-start"
                                disabled={splits.length >= 20}
                                onClick={() =>
                                    form.setData('splits', [
                                        ...(splits.length > 0
                                            ? splits
                                            : [
                                                  {
                                                      category_id:
                                                          form.data.category_id,
                                                      amount: '',
                                                  },
                                              ]),
                                        {
                                            category_id: '',
                                            // What is left, when that is known.
                                            amount:
                                                splits.length > 0 &&
                                                left !== null &&
                                                left !== '0' &&
                                                !left.startsWith('-')
                                                    ? left
                                                    : '',
                                        },
                                    ])
                                }
                            >
                                <Split />
                                {splits.length === 0
                                    ? t('Split into parts')
                                    : t('Add a part')}
                            </Button>
                            <F id={`cp-${row.id}`} label={t('Counterparty')}>
                                <CounterpartyPicker
                                    id={`cp-${row.id}`}
                                    counterparties={counterparties}
                                    value={form.data.counterparty_id}
                                    onChange={(v) =>
                                        form.setData('counterparty_id', v)
                                    }
                                />
                            </F>
                        </>
                    )}
                    <F id={`desc-${row.id}`} label={t('Description')}>
                        <Textarea
                            id={`desc-${row.id}`}
                            rows={2}
                            value={form.data.description}
                            onChange={(e) =>
                                form.setData('description', e.target.value)
                            }
                        />
                    </F>
                    <label className="flex items-center gap-2 text-sm">
                        <Checkbox
                            checked={form.data.post}
                            onCheckedChange={(v) =>
                                form.setData('post', v === true)
                            }
                        />
                        {t('Post now')}
                    </label>
                    {canBeRule && (
                        <div className="grid gap-3">
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={form.data.always}
                                    onCheckedChange={(v) =>
                                        form.setData('always', v === true)
                                    }
                                />
                                {t('Always like this')}
                            </label>
                            {form.data.always && (
                                <div className="grid gap-3 rounded-md border p-3">
                                    <F
                                        id={`rule-${row.id}`}
                                        label={t(
                                            'When the bank’s text has these words',
                                        )}
                                        error={splitErrors['rule.text']}
                                    >
                                        <Input
                                            id={`rule-${row.id}`}
                                            value={form.data.rule_text}
                                            maxLength={120}
                                            required
                                            onChange={(e) =>
                                                form.setData(
                                                    'rule_text',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </F>
                                    {row.suggestion?.rule ===
                                        form.data.rule_text && (
                                        <p className="text-xs text-muted-foreground">
                                            {t(
                                                'This changes the rule you already have.',
                                            )}
                                        </p>
                                    )}
                                    <AutoPost
                                        error={splitErrors['rule.auto_post']}
                                        checked={form.data.rule_auto}
                                        onChange={(v) =>
                                            form.setData('rule_auto', v)
                                        }
                                    />
                                </div>
                            )}
                        </div>
                    )}
                    <InputError
                        message={
                            (form.errors as Record<string, string | undefined>)
                                .row ??
                            (form.errors as Record<string, string | undefined>)
                                .rate ??
                            (form.errors as Record<string, string | undefined>)
                                .rate_other
                        }
                    />
                    {confirming && (
                        <p
                            role="alert"
                            className="rounded-md bg-warning-soft p-3 text-sm text-warning"
                        >
                            {t(
                                'This line may already be in the books. Book it anyway?',
                            )}
                        </p>
                    )}
                    <DialogFooter>
                        {confirming && (
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setConfirming(false)}
                            >
                                {t('Cancel')}
                            </Button>
                        )}
                        <Button
                            type="submit"
                            disabled={
                                form.processing ||
                                (splits.length > 0 && !partsFit)
                            }
                        >
                            {confirming ? t('Book anyway') : t('Book')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function LinkDialog({ row }: { row: Row }) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const form = useForm({ journal_entry_id: '' });

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button variant="ghost" size="sm">
                    {t('Match')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        form.post(bankInbox.link.url(row.id), {
                            preserveScroll: true,
                            onSuccess: () => setOpen(false),
                        });
                    }}
                    className="grid gap-4"
                >
                    <DialogHeader>
                        <DialogTitle>
                            {t('Match to an existing entry')}
                        </DialogTitle>
                        <DialogDescription>
                            {t(
                                'When the payment is already in the books, enter the entry’s ID (from its address).',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <Input
                        aria-label={t('Entry ID')}
                        inputMode="numeric"
                        value={form.data.journal_entry_id}
                        onChange={(e) =>
                            form.setData('journal_entry_id', e.target.value)
                        }
                        required
                    />
                    <InputError message={form.errors.journal_entry_id} />
                    <DialogFooter>
                        <Button type="submit" disabled={form.processing}>
                            {t('Match')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

const COLUMN_FIELDS = [
    'date',
    'amount',
    'debit',
    'credit',
    'description',
    'reference',
    'counterparty',
    'fee',
] as const;

function ImportDialog({ accounts }: { accounts: Props['importAccounts'] }) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const [header, setHeader] = useState<string[]>([]);
    const initial = (id: string) => {
        const m = accounts.find((a) => String(a.id) === id)?.mapping ?? {};

        return {
            delimiter: ',',
            has_header: true,
            date: '0',
            date_format: 'Y-m-d',
            amount: '1',
            debit: '',
            credit: '',
            description: String(2),
            reference: '',
            counterparty: '',
            fee: '',
            decimal: '.',
            ...Object.fromEntries(
                Object.entries(m).map(([k, v]) => [
                    k,
                    // Stored flags may come back as "1"/"0".
                    k === 'has_header'
                        ? v === true || v === 1 || v === '1'
                        : v === null
                          ? ''
                          : typeof v === 'boolean'
                            ? v
                            : String(v),
                ]),
            ),
        } as Record<string, string | boolean>;
    };
    const form = useForm<{
        money_account_id: string;
        file: File | null;
        mapping: Record<string, string | boolean>;
    }>({
        money_account_id: String(accounts[0]?.id ?? ''),
        file: null,
        mapping: initial(String(accounts[0]?.id ?? '')),
    });
    const errors = form.errors as Record<string, string | undefined>;
    const setMap = (k: string, v: string | boolean) => {
        const next = { ...form.data.mapping, [k]: v };
        // One signed amount column, or separate money out/in columns.
        if ((k === 'debit' || k === 'credit') && v !== '') {
            next.amount = '';
        }
        if (k === 'amount' && v !== '') {
            next.debit = '';
            next.credit = '';
        }
        form.setData('mapping', next);
    };

    const readHeader = async (file: File, delimiter: string) => {
        const first =
            (await file.slice(0, 4096).text())
                .replace(/^﻿/, '')
                .split(/\r?\n/)[0] ?? '';
        setHeader(splitCsvLine(first, delimiter));
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            mapping: Object.fromEntries(
                Object.entries(d.mapping).map(([k, v]) => [
                    k,
                    v === '' ? null : v,
                ]),
            ),
        }));
        form.post(bankInbox.store.url(), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    const columnSelect = (field: string, label: string) => (
        <F id={`map-${field}`} label={label}>
            <NativeSelect
                id={`map-${field}`}
                value={String(form.data.mapping[field] ?? '')}
                onChange={(e) => setMap(field, e.target.value)}
            >
                <option value="">—</option>
                {(header.length
                    ? header
                    : Array.from({ length: 10 }, (_, i) =>
                          t('Column :n', { n: i + 1 }),
                      )
                ).map((h, i) => (
                    <option key={i} value={i}>
                        {h || t('Column :n', { n: i + 1 })}
                    </option>
                ))}
            </NativeSelect>
        </F>
    );
    const fieldLabels: Record<(typeof COLUMN_FIELDS)[number], string> = {
        date: t('Date'),
        amount: t('Amount (signed)'),
        debit: t('Money out'),
        credit: t('Money in'),
        description: t('Description'),
        reference: t('Reference'),
        counterparty: t('Counterparty'),
        fee: t('Fee (money out)'),
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button>
                    <Upload />
                    {t('Import statement')}
                </Button>
            </DialogTrigger>
            <DialogContent className="sm:max-w-2xl">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>
                            {t('Import a bank statement')}
                        </DialogTitle>
                        <DialogDescription>
                            {t(
                                'Lines already imported (same date, amount and reference) are set aside as possible duplicates.',
                            )}{' '}
                            {t(
                                'A time after the date is ignored; a fee column is added to the money out.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <F
                            id="imp-account"
                            label={t('Account')}
                            error={errors.money_account_id}
                        >
                            <NativeSelect
                                id="imp-account"
                                value={form.data.money_account_id}
                                onChange={(e) =>
                                    form.setData((d) => ({
                                        ...d,
                                        money_account_id: e.target.value,
                                        mapping: initial(e.target.value),
                                    }))
                                }
                            >
                                {accounts.map((a) => (
                                    <option key={a.id} value={a.id}>
                                        {a.name} ({a.entity}, {a.currency})
                                    </option>
                                ))}
                            </NativeSelect>
                        </F>
                        <F
                            id="imp-file"
                            label={t('CSV file')}
                            error={errors.file}
                        >
                            <Input
                                id="imp-file"
                                type="file"
                                accept=".csv,text/csv,text/plain"
                                onChange={(e) => {
                                    const f = e.target.files?.[0] ?? null;
                                    form.setData('file', f);
                                    if (f)
                                        void readHeader(
                                            f,
                                            String(form.data.mapping.delimiter),
                                        );
                                }}
                            />
                        </F>
                        <F id="imp-delim" label={t('Separator')}>
                            <NativeSelect
                                id="imp-delim"
                                value={String(form.data.mapping.delimiter)}
                                onChange={(e) => {
                                    setMap('delimiter', e.target.value);
                                    if (form.data.file)
                                        void readHeader(
                                            form.data.file,
                                            e.target.value,
                                        );
                                }}
                            >
                                <option value=",">,</option>
                                <option value=";">;</option>
                                <option value={'\t'}>{t('Tab')}</option>
                                <option value="|">|</option>
                            </NativeSelect>
                        </F>
                        <F id="imp-dfmt" label={t('Date format')}>
                            <NativeSelect
                                id="imp-dfmt"
                                value={String(form.data.mapping.date_format)}
                                onChange={(e) =>
                                    setMap('date_format', e.target.value)
                                }
                            >
                                {[
                                    'Y-m-d',
                                    'd.m.Y',
                                    'd/m/Y',
                                    'm/d/Y',
                                    'd-m-Y',
                                    'Y/m/d',
                                ].map((f) => (
                                    <option key={f} value={f}>
                                        {f
                                            .replace('Y', 'YYYY')
                                            .replace('m', 'MM')
                                            .replace('d', 'DD')}
                                    </option>
                                ))}
                            </NativeSelect>
                        </F>
                        <F id="imp-dec" label={t('Decimal separator')}>
                            <NativeSelect
                                id="imp-dec"
                                value={String(form.data.mapping.decimal)}
                                onChange={(e) =>
                                    setMap('decimal', e.target.value)
                                }
                            >
                                <option value=".">1234.56</option>
                                <option value=",">1234,56</option>
                            </NativeSelect>
                        </F>
                        <label className="flex items-center gap-2 self-end pb-2 text-sm">
                            <Checkbox
                                checked={form.data.mapping.has_header === true}
                                onCheckedChange={(v) =>
                                    setMap('has_header', v === true)
                                }
                            />
                            {t('First line is a header')}
                        </label>
                        {COLUMN_FIELDS.map((f) => (
                            <div key={f}>{columnSelect(f, fieldLabels[f])}</div>
                        ))}
                    </div>
                    <InputError
                        message={
                            errors.mapping ??
                            Object.entries(errors).find(([k]) =>
                                k.startsWith('mapping.'),
                            )?.[1]
                        }
                    />
                    <DialogFooter>
                        <Button
                            type="submit"
                            disabled={form.processing || !form.data.file}
                        >
                            {t('Import')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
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
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            {children}
            <InputError message={error} />
        </div>
    );
}

BankInbox.layout = {
    breadcrumbs: [{ title: 'Bank inbox', href: bankInbox.index() }],
};

/** Split one CSV line, honouring "quoted, fields" and "" escapes. */
function splitCsvLine(line: string, delimiter: string): string[] {
    const cells: string[] = [];
    let cell = '';
    let quoted = false;
    for (let i = 0; i < line.length; i++) {
        const c = line[i];
        if (quoted) {
            if (c === '"' && line[i + 1] === '"') {
                cell += '"';
                i++;
            } else if (c === '"') {
                quoted = false;
            } else {
                cell += c;
            }
        } else if (c === '"') {
            quoted = true;
        } else if (c === delimiter) {
            cells.push(cell.trim());
            cell = '';
        } else {
            cell += c;
        }
    }
    cells.push(cell.trim());

    return cells;
}
