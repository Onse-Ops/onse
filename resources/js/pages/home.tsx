import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowDownLeft, ArrowUpRight, TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { Money } from '@/components/money';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useTrans } from '@/hooks/use-trans';
import { formatDate, todayLocal } from '@/lib/intl';
import { isZero } from '@/lib/money';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';
import budgets from '@/routes/budgets';
import bankInbox from '@/routes/finance/bank-inbox';
import drafts from '@/routes/finance/drafts';
import moneyAccounts from '@/routes/finance/money-accounts';
import payments from '@/routes/finance/payments';
import transactions from '@/routes/finance/transactions';
import wallets from '@/routes/finance/wallets';
import pnl from '@/routes/pnl';
import setupRoutes from '@/routes/setup';
import type { InboxCounts } from '@/lib/navigation';

type Have = {
    currency: string;
    total: string;
    change: string | null;
    incomplete: boolean;
    accounts: {
        id: number;
        name: string;
        books: string | null;
        currency: string;
        native: string;
        amount: string | null;
    }[];
};
type Month = {
    currency: string;
    in: string;
    out: string;
    left: string;
    usual: { in: string; out: string; left: string; months: number } | null;
    incomplete: boolean;
};
type Budget = {
    currency: string;
    lines: {
        name: string;
        spent: string;
        planned: string;
        percent: number;
        over: boolean;
    }[];
    more: number;
    incomplete: boolean;
};
type DueRow = {
    key: string;
    name: string;
    counterparty: string | null;
    type: 'income' | 'expense';
    dueOn: string;
    amount: string;
    currency: string;
    stateLabel: string;
};
type Due = {
    late: DueRow[];
    coming: DueRow[];
    short: { id: number; name: string; currency: string; short: string }[];
    checked: boolean;
};
type Widgets = Partial<{
    have: Have | null;
    month: Month | null;
    budget: Budget | null;
    due: Due | null;
    to_sort: true | null;
}>;

const SHOWN = 6;
const whole = { maxDecimals: 0, minDecimals: 0 } as const;

/** Home of an edition that names its widgets; the order comes from the server. */
export default function Home({
    widgets,
    setup,
}: {
    widgets: Widgets;
    setup: boolean;
}) {
    const { t, locale } = useTrans();
    const { auth } = usePage().props;
    const shown = (Object.keys(widgets) as (keyof Widgets)[]).filter(
        (key) => widgets[key] != null,
    );
    const render: Record<keyof Widgets, () => ReactNode> = {
        have: () => widgets.have && <HaveWidget {...widgets.have} />,
        month: () => widgets.month && <MonthWidget {...widgets.month} />,
        to_sort: () => <ToSortWidget />,
        due: () => widgets.due && <DueWidget {...widgets.due} />,
        budget: () => widgets.budget && <BudgetWidget {...widgets.budget} />,
    };

    return (
        <>
            <Head title={t('Dashboard')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <h1 className="text-[1.75rem] leading-tight font-semibold tracking-[-0.02em]">
                            {t('Welcome, :name', { name: auth.user.name })}
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {formatDate(todayLocal(), locale)}
                        </p>
                    </div>
                    <div className="flex gap-2">
                        {setup && (
                            <Button asChild variant="outline">
                                <Link href={setupRoutes.show().url}>
                                    {t('Continue setup')}
                                </Link>
                            </Button>
                        )}
                        {auth.can['finance.post'] && (
                            <Button asChild>
                                <Link href={transactions.create('expense').url}>
                                    {t('Record an expense')}
                                </Link>
                            </Button>
                        )}
                    </div>
                </div>
                {shown.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Nothing is shared with you yet. Ask the owner for access.',
                        )}
                    </p>
                ) : (
                    <div className="gap-4 lg:columns-2">
                        {shown.map((key) => (
                            <div key={key} className="mb-4 break-inside-avoid">
                                {render[key]()}
                            </div>
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}

function Widget({
    title,
    href,
    link,
    incomplete = false,
    children,
}: {
    title: string;
    href?: string;
    link?: string;
    incomplete?: boolean;
    children: ReactNode;
}) {
    const { t } = useTrans();

    return (
        <section className="flex flex-col gap-4 surface p-5">
            <div className="flex items-center justify-between gap-2">
                <h2 className="text-sm font-medium">{title}</h2>
                {href && (
                    <Link
                        href={href}
                        className="text-sm font-medium text-primary hover:underline"
                    >
                        {link ?? t('View')}
                    </Link>
                )}
            </div>
            {children}
            {incomplete && (
                <p className="text-xs text-warning">
                    {t(
                        'Some figures leave out amounts without an exchange rate.',
                    )}
                </p>
            )}
        </section>
    );
}

function HaveWidget({ currency, total, change, incomplete, accounts }: Have) {
    const { t } = useTrans();

    return (
        <Widget
            title={t('What we have')}
            href={moneyAccounts.index().url}
            incomplete={incomplete}
        >
            <div>
                <p className="text-3xl leading-tight font-medium tracking-[-0.02em] tabular-nums">
                    <Money value={total} currency={currency} {...whole} />
                </p>
                {change !== null && (
                    <p className="mt-1 flex items-center gap-1 text-sm text-muted-foreground">
                        {isZero(change) ? (
                            t('The same as at the end of last month')
                        ) : (
                            <>
                                <Money
                                    value={change}
                                    currency={currency}
                                    signed
                                    {...whole}
                                />
                                {t('since the end of last month')}
                            </>
                        )}
                    </p>
                )}
            </div>
            {accounts.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('No accounts yet.')}
                </p>
            ) : (
                <ul className="divide-y text-sm">
                    {accounts.slice(0, SHOWN).map((a) => (
                        <li
                            key={a.id}
                            className="flex items-baseline justify-between gap-3 py-2"
                        >
                            <span className="min-w-0 truncate">
                                {a.name}
                                {a.books && (
                                    <span className="ms-2 text-xs text-muted-foreground">
                                        {a.books}
                                    </span>
                                )}
                            </span>
                            <span className="shrink-0 text-end tabular-nums">
                                <Money value={a.native} currency={a.currency} />
                            </span>
                        </li>
                    ))}
                    {accounts.length > SHOWN && (
                        <li className="pt-2 text-xs text-muted-foreground">
                            {t('and :n more', { n: accounts.length - SHOWN })}
                        </li>
                    )}
                </ul>
            )}
        </Widget>
    );
}

function MonthWidget({ currency, usual, incomplete, ...m }: Month) {
    const { t } = useTrans();
    const rows = [
        { key: 'in' as const, label: t('Came in') },
        { key: 'out' as const, label: t('Went out') },
        { key: 'left' as const, label: t('Left over') },
    ];

    return (
        <Widget
            title={t('This month')}
            href={pnl.index().url}
            incomplete={incomplete}
        >
            <table className="w-full text-sm">
                <thead>
                    <tr className="text-xs text-muted-foreground">
                        <th className="pb-2 text-start font-normal">
                            <span className="sr-only">{t('Amount')}</span>
                        </th>
                        <th className="pb-2 text-end font-normal">
                            {t('So far')}
                        </th>
                        <th className="pb-2 text-end font-normal">
                            {t('Usual month')}
                        </th>
                    </tr>
                </thead>
                <tbody className="divide-y">
                    {rows.map((r) => (
                        <tr
                            key={r.key}
                            className={cn(r.key === 'left' && 'font-medium')}
                        >
                            <th
                                scope="row"
                                className={cn(
                                    'py-2 text-start',
                                    r.key !== 'left' && 'font-normal',
                                )}
                            >
                                {r.label}
                            </th>
                            <td className="py-2 text-end">
                                <Money
                                    value={m[r.key]}
                                    currency={currency}
                                    tone={r.key === 'left' ? 'auto' : 'none'}
                                    {...whole}
                                />
                            </td>
                            <td className="py-2 text-end text-muted-foreground">
                                {usual ? (
                                    <Money
                                        value={usual[r.key]}
                                        currency={currency}
                                        tone="none"
                                        {...whole}
                                    />
                                ) : (
                                    '—'
                                )}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
            <p className="text-xs text-muted-foreground">
                {usual
                    ? t('Usual month: the average of finished months (:n).', {
                          n: usual.months,
                      })
                    : t('The usual month appears after the first full month.')}
            </p>
        </Widget>
    );
}

function ToSortWidget() {
    const { t } = useTrans();
    const { inboxCounts, auth } = usePage().props;
    const counts: InboxCounts = inboxCounts ?? {};
    const rows = [
        {
            label: t('Bank lines'),
            n: counts.bank ?? 0,
            href: bankInbox.index().url,
            show: !!auth.can['finance.view'],
        },
        {
            label: t('Wallet transfers'),
            n: counts.wallets ?? 0,
            href: wallets.inbox().url,
            show: !!auth.can['wallets.view'],
        },
        {
            label: t('Drafts'),
            n: counts.drafts ?? 0,
            href: drafts.index().url,
            show: true,
        },
    ].filter((r) => r.show && r.n > 0);

    return (
        <Widget title={t('To sort')}>
            {rows.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('Nothing waits for you.')}
                </p>
            ) : (
                <ul className="divide-y text-sm">
                    {rows.map((r) => (
                        <li key={r.label}>
                            <Link
                                href={r.href}
                                className="flex items-center justify-between gap-3 py-2 hover:underline"
                            >
                                {r.label}
                                <Badge variant="secondary">{r.n}</Badge>
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </Widget>
    );
}

function DueWidget({ late, coming, short, checked }: Due) {
    const { t } = useTrans();
    const rows = [...late, ...coming];

    return (
        <Widget title={t('Due soon')} href={payments.index().url}>
            {short.map((a) => (
                <p
                    key={a.id}
                    className="flex items-start gap-2 rounded-lg bg-warning/10 p-3 text-sm"
                >
                    <TriangleAlert
                        className="mt-0.5 size-4 shrink-0 text-warning"
                        aria-hidden
                    />
                    <span>
                        {t('Not enough on :account. Short by', {
                            account: a.name,
                        })}{' '}
                        <Money
                            value={a.short}
                            currency={a.currency}
                            tone="none"
                        />
                    </span>
                </p>
            ))}
            {rows.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('Nothing is due in the next 14 days.')}
                </p>
            ) : (
                <ul className="divide-y text-sm">
                    {late.slice(0, SHOWN).map((r) => (
                        <DueItem key={r.key} row={r} late />
                    ))}
                    {coming
                        .slice(0, Math.max(0, SHOWN - late.length))
                        .map((r) => (
                            <DueItem key={r.key} row={r} />
                        ))}
                    {rows.length > SHOWN && (
                        <li className="pt-2 text-xs text-muted-foreground">
                            {t('and :n more', { n: rows.length - SHOWN })}
                        </li>
                    )}
                </ul>
            )}
            {checked && short.length === 0 && rows.length > 0 && (
                <p className="text-xs text-muted-foreground">
                    {t('The accounts cover these payments.')}
                </p>
            )}
        </Widget>
    );
}

function DueItem({ row, late = false }: { row: DueRow; late?: boolean }) {
    const { t, locale } = useTrans();
    const Icon = row.type === 'income' ? ArrowDownLeft : ArrowUpRight;

    return (
        <li className="flex items-center justify-between gap-3 py-2">
            <span className="flex min-w-0 items-center gap-2">
                <Icon
                    className="size-4 shrink-0 text-muted-foreground"
                    role="img"
                    aria-label={
                        row.type === 'income' ? t('Income') : t('Expense')
                    }
                />
                <span className="min-w-0">
                    <span className="block truncate">{row.name}</span>
                    <span
                        className={cn(
                            'text-xs',
                            late ? 'text-warning' : 'text-muted-foreground',
                        )}
                    >
                        {formatDate(row.dueOn, locale)}
                        {late && ` · ${row.stateLabel}`}
                    </span>
                </span>
            </span>
            <span className="shrink-0">
                <Money value={row.amount} currency={row.currency} tone="none" />
            </span>
        </li>
    );
}

function BudgetWidget({ currency, lines, more, incomplete }: Budget) {
    const { t } = useTrans();

    return (
        <Widget
            title={t('Budget')}
            href={budgets.index().url}
            incomplete={incomplete}
        >
            {lines.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    {t('No plan for this month yet.')}
                </p>
            ) : (
                <ul className="grid gap-3 text-sm">
                    {lines.map((l) => (
                        <li key={l.name} className="grid gap-1.5">
                            <div className="flex justify-between gap-3">
                                <span className="truncate">{l.name}</span>
                                <span
                                    className={cn(
                                        'shrink-0 tabular-nums',
                                        l.over
                                            ? 'text-negative'
                                            : 'text-muted-foreground',
                                    )}
                                >
                                    <Money
                                        value={l.spent}
                                        currency={currency}
                                        hideCurrency
                                        tone="none"
                                        {...whole}
                                    />
                                    {' / '}
                                    <Money
                                        value={l.planned}
                                        currency={currency}
                                        tone="none"
                                        {...whole}
                                    />
                                    {` · ${l.percent}%`}
                                </span>
                            </div>
                            <div
                                className="h-1.5 overflow-hidden rounded-full bg-muted"
                                aria-hidden
                            >
                                <div
                                    className={cn(
                                        'h-full rounded-full',
                                        l.over
                                            ? 'bg-negative'
                                            : l.percent >= 80
                                              ? 'bg-warning'
                                              : 'bg-positive',
                                    )}
                                    style={{
                                        width: `${Math.max(0, Math.min(100, l.percent))}%`,
                                    }}
                                />
                            </div>
                        </li>
                    ))}
                    {more > 0 && (
                        <li className="text-xs text-muted-foreground">
                            {t('and :n more', { n: more })}
                        </li>
                    )}
                </ul>
            )}
        </Widget>
    );
}

Home.layout = {
    breadcrumbs: [{ title: 'Dashboard', href: dashboard() }],
};
