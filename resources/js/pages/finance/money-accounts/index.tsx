import { Head, Link, router } from '@inertiajs/react';
import { action } from '@/lib/action';
import { Money } from '@/components/money';
import { Archive, ArchiveRestore, ArrowDown, Pencil, Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { formatDate } from '@/lib/intl';
import { formatAmount } from '@/lib/money';
import moneyAccounts from '@/routes/finance/money-accounts';
import { statement } from '@/routes/finance/reports';

type Row = {
    id: number;
    name: string;
    type: string;
    typeLabel: string;
    currency: string;
    institution: string | null;
    identifier: string | null;
    person: string | null;
    entity: { id: number; code: string; currency: string };
    glAccountId: number;
    glCode: string;
    archived: boolean;
    canManage: boolean;
    balance: {
        native: string;
        functional: string;
        reporting: string | null;
    } | null;
    entries: number;
    lastUsed: string | null;
};

type Sort = 'balance' | 'usage' | 'name';

const SORT_KEY = 'money-accounts.sort';

/** Most money first; then most used; accounts without a rate go last. */
function sortRows(rows: Row[], sort: Sort): Row[] {
    const value = (r: Row) =>
        r.balance?.reporting != null
            ? Math.abs(Number(r.balance.reporting))
            : -1;
    const byName = (a: Row, b: Row) =>
        a.entity.code.localeCompare(b.entity.code) ||
        a.name.localeCompare(b.name);

    return [...rows].sort((a, b) => {
        if (sort === 'balance') {
            return value(b) - value(a) || b.entries - a.entries || byName(a, b);
        }
        if (sort === 'usage') {
            return b.entries - a.entries || value(b) - value(a) || byName(a, b);
        }

        return byName(a, b);
    });
}

function initialSort(): Sort {
    try {
        const saved = window.localStorage.getItem(SORT_KEY);
        if (saved === 'balance' || saved === 'usage' || saved === 'name') {
            return saved;
        }
    } catch {
        // Storage unavailable: use the default.
    }

    return 'balance';
}

type Props = {
    accounts: Row[];
    reportingCurrency: string;
    totals: { assets: string; owed: string; incomplete: boolean };
    filters: { archived: boolean };
    canCreate: boolean;
};

export default function MoneyAccountsIndex({
    accounts,
    reportingCurrency,
    totals,
    filters,
    canCreate,
}: Props) {
    const { t, locale } = useTrans();
    const [sort, setSort] = useState<Sort>(initialSort);
    const rows = useMemo(() => sortRows(accounts, sort), [accounts, sort]);
    const chooseSort = (next: Sort) => {
        setSort(next);
        try {
            window.localStorage.setItem(SORT_KEY, next);
        } catch {
            // Not remembered: fine.
        }
    };
    const header = (key: Sort, label: string, className = '') => (
        <TableHead
            phone="sort"
            className={className}
            aria-sort={sort === key ? 'descending' : undefined}
        >
            <button
                type="button"
                onClick={() => chooseSort(key)}
                className={`inline-flex items-center gap-1 hover:text-foreground pointer-coarse:min-h-11 ${sort === key ? 'text-foreground' : ''}`}
            >
                {label}
                {sort === key && <ArrowDown className="size-3.5" />}
            </button>
        </TableHead>
    );

    return (
        <>
            <Head title={t('Money accounts')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Money accounts')}
                    description={t(
                        'Banks, cash, cards, wallets — and money people paid on the company’s behalf.',
                    )}
                    actions={
                        canCreate && (
                            <Button asChild>
                                <Link href={moneyAccounts.create()}>
                                    <Plus />
                                    {t('Add account')}
                                </Link>
                            </Button>
                        )
                    }
                />

                {!filters.archived && accounts.length > 0 && (
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="surface p-4">
                            <div className="text-sm text-muted-foreground">
                                {t('Total balance')}
                            </div>
                            <div className="text-2xl font-medium tracking-tight tabular-nums">
                                <Money
                                    value={totals.assets}
                                    currency={reportingCurrency}
                                />
                            </div>
                        </div>
                        <div className="surface p-4">
                            <div className="text-sm text-muted-foreground">
                                {t('Owed to individuals')}
                            </div>
                            <div className="text-2xl font-medium tracking-tight tabular-nums">
                                <Money
                                    value={totals.owed}
                                    currency={reportingCurrency}
                                />
                            </div>
                        </div>
                        {totals.incomplete && (
                            <p className="text-xs text-warning sm:col-span-2">
                                {t(
                                    'Some balances are missing from the totals because an exchange rate is missing.',
                                )}
                            </p>
                        )}
                    </div>
                )}

                <label className="flex items-center gap-2 text-sm">
                    <Checkbox
                        checked={filters.archived}
                        onCheckedChange={(v) =>
                            router.get(
                                moneyAccounts.index().url,
                                v === true ? { archived: 1 } : {},
                                { preserveState: true, replace: true },
                            )
                        }
                    />
                    {t('Archived only')}
                </label>
                {filters.archived && (
                    <p className="-mt-3 text-sm text-pretty text-muted-foreground">
                        {t(
                            'Archived accounts keep their history and stay in reports and statements. They cannot be used for new transactions until restored.',
                        )}
                    </p>
                )}

                <div className="surface">
                    <Table phone="lines">
                        <TableHeader>
                            <TableRow>
                                {header('name', t('Account'))}
                                <TableHead>{t('Entity')}</TableHead>
                                {header(
                                    'usage',
                                    t('Transactions'),
                                    'text-right',
                                )}
                                <TableHead className="text-right">
                                    {t('Balance')}
                                </TableHead>
                                {header(
                                    'balance',
                                    t('In :currency', {
                                        currency: reportingCurrency,
                                    }),
                                    'text-right',
                                )}
                                <TableHead className="w-24" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {accounts.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={6}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No accounts yet.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {rows.map((a) => (
                                <TableRow key={a.id}>
                                    <TableCell phone="title">
                                        <Link
                                            data-row-link
                                            href={statement({
                                                query: {
                                                    entity: a.entity.id,
                                                    account: a.glAccountId,
                                                },
                                            })}
                                            className="font-medium hover:underline"
                                        >
                                            {a.name}
                                        </Link>
                                        <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                                            <Badge variant="outline">
                                                {a.typeLabel}
                                            </Badge>
                                            {a.person && (
                                                <span>{a.person}</span>
                                            )}
                                            {a.institution && (
                                                <span>{a.institution}</span>
                                            )}
                                            {a.identifier && (
                                                <span className="font-mono">
                                                    {a.identifier}
                                                </span>
                                            )}
                                        </div>
                                    </TableCell>
                                    <TableCell
                                        phone="detail"
                                        className="font-mono"
                                    >
                                        {a.entity.code}
                                    </TableCell>
                                    <TableCell
                                        phone="hidden"
                                        className="text-right whitespace-nowrap tabular-nums"
                                    >
                                        {a.entries}
                                        {a.lastUsed && (
                                            <div className="text-xs text-muted-foreground">
                                                {t('last :date', {
                                                    date: formatDate(
                                                        a.lastUsed,
                                                        locale,
                                                    ),
                                                })}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell
                                        phone="amount"
                                        className="text-right whitespace-nowrap tabular-nums"
                                    >
                                        <Money
                                            value={a.balance?.native}
                                            currency={a.currency}
                                        />
                                    </TableCell>
                                    <TableCell
                                        phone={
                                            a.currency === reportingCurrency
                                                ? 'hidden'
                                                : 'detail'
                                        }
                                        className="text-right whitespace-nowrap text-muted-foreground tabular-nums"
                                    >
                                        {a.balance?.reporting
                                            ? formatAmount(
                                                  a.balance.reporting,
                                                  reportingCurrency,
                                                  locale,
                                              )
                                            : t('no rate')}
                                    </TableCell>
                                    <TableCell
                                        phone="actions"
                                        className="text-right phone:-my-3"
                                    >
                                        {a.canManage && (
                                            <>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    asChild
                                                    aria-label={t('Edit')}
                                                >
                                                    <Link
                                                        href={moneyAccounts.edit(
                                                            a.id,
                                                        )}
                                                    >
                                                        <Pencil />
                                                    </Link>
                                                </Button>
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label={
                                                        a.archived
                                                            ? t('Restore')
                                                            : t('Archive')
                                                    }
                                                    onClick={() =>
                                                        action.post(
                                                            moneyAccounts.archive.url(
                                                                a.id,
                                                            ),
                                                            {},
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    {a.archived ? (
                                                        <ArchiveRestore />
                                                    ) : (
                                                        <Archive />
                                                    )}
                                                </Button>
                                            </>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </div>
        </>
    );
}

MoneyAccountsIndex.layout = {
    breadcrumbs: [{ title: 'Money accounts', href: moneyAccounts.index() }],
};
