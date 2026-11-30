import { Head, Link, usePage } from '@inertiajs/react';
import {
    ArrowUpRight,
    Banknote,
    Building2,
    FileSignature,
    Flame,
    Inbox,
    ShieldCheck,
    TrendingUp,
    Users,
    Wallet,
} from 'lucide-react';
import type { ReactNode } from 'react';
import { Money } from '@/components/money';
import { Badge } from '@/components/ui/badge';
import { useTrans } from '@/hooks/use-trans';
import { formatDate, todayLocal } from '@/lib/intl';
import { formatAmount, isZero } from '@/lib/money';
import { cn } from '@/lib/utils';
import { dashboard } from '@/routes';
import users from '@/routes/admin/users';
import moneyAccounts from '@/routes/finance/money-accounts';
import financeWallets from '@/routes/finance/wallets';
import entities from '@/routes/holding/entities';
import payroll from '@/routes/payroll';
import agreements from '@/routes/people/agreements';
import pnl from '@/routes/pnl';

type Period = {
    from: string;
    unmapped: boolean;
    revenue: string;
    costs: string;
    net: string;
    budgetNet: string | null;
};

type Props = {
    cash: {
        total: string;
        currency: string;
        accounts: number;
        incomplete: boolean;
        byEntity: { code: string; amount: string }[];
        byCurrency: {
            currency: string;
            native: string;
            amount: string | null;
        }[];
    } | null;
    pnl: {
        currency: string;
        incomplete: boolean;
        consolidated: boolean;
        mtd: Period;
        ytd: Period;
        ytdBasis: 'fiscal' | 'calendar' | 'both';
        burn: string;
        runwayMonths: string | null;
    } | null;
    tasks: {
        payrollDue?: { currency: string; amount: string }[];
        payrollToApprove?: number;
        awaitingSignature?: number;
        expiringSoon?: number;
        walletInbox?: number;
    };
    myRoles: { role: string; entity: string | null; source: string }[];
    stats: { entities: number | null; users: number | null };
};

/** Display-only share of a total (bars), never used for money maths. */
function share(part: string | null, whole: number): number {
    const n = Math.abs(Number(part ?? 0));

    return whole > 0 && Number.isFinite(n)
        ? Math.min(100, (n / whole) * 100)
        : 0;
}

export default function Dashboard({
    cash,
    pnl: summary,
    tasks,
    myRoles,
    stats,
}: Props) {
    const { t, locale } = useTrans();
    const { auth } = usePage().props;
    const cashTotal = Math.abs(Number(cash?.total ?? 0));

    return (
        <>
            <Head title={t('Dashboard')} />
            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div className="flex flex-wrap items-end justify-between gap-2">
                    <div>
                        <p className="eyebrow">
                            {formatDate(todayLocal(), locale)}
                        </p>
                        <h1 className="mt-1 text-2xl font-semibold tracking-[-0.02em]">
                            {t('Welcome, :name', { name: auth.user.name })}
                        </h1>
                    </div>
                    {summary?.incomplete && (
                        <Badge variant="warning">
                            {t(
                                'Some figures leave out amounts without an exchange rate.',
                            )}
                        </Badge>
                    )}
                </div>

                {(cash || summary) && (
                    <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                        {cash && (
                            <Kpi
                                icon={<Wallet />}
                                label={t('Cash and wallets')}
                                href={moneyAccounts.index().url}
                                value={
                                    <Money
                                        value={cash.total}
                                        currency={cash.currency}
                                        maxDecimals={0}
                                        minDecimals={0}
                                    />
                                }
                                note={
                                    cash.incomplete
                                        ? t(
                                              'Some accounts have no exchange rate.',
                                          )
                                        : undefined
                                }
                            >
                                <ul className="space-y-2">
                                    {cash.byEntity.map((e) => (
                                        <li key={e.code} className="space-y-1">
                                            <div className="flex justify-between gap-2 text-xs">
                                                <span className="font-mono text-muted-foreground">
                                                    {e.code}
                                                </span>
                                                <Money
                                                    value={e.amount}
                                                    currency={cash.currency}
                                                    hideCurrency
                                                    maxDecimals={0}
                                                    minDecimals={0}
                                                />
                                            </div>
                                            <Bar
                                                value={share(
                                                    e.amount,
                                                    cashTotal,
                                                )}
                                                className="bg-chart-1"
                                            />
                                        </li>
                                    ))}
                                </ul>
                                {cash.byCurrency.length > 1 && (
                                    <ul className="mt-3 space-y-1 border-t pt-3 text-xs">
                                        {cash.byCurrency.map((c) => (
                                            <li
                                                key={c.currency}
                                                className="flex justify-between gap-2"
                                            >
                                                <Money
                                                    value={c.native}
                                                    currency={c.currency}
                                                />
                                                <span className="text-muted-foreground">
                                                    <Money
                                                        value={c.amount}
                                                        currency={cash.currency}
                                                        tone="none"
                                                        maxDecimals={0}
                                                        minDecimals={0}
                                                    />
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </Kpi>
                        )}
                        {summary && (
                            <>
                                <PeriodKpi
                                    title={t('This month')}
                                    period={summary.mtd}
                                    currency={summary.currency}
                                />
                                <PeriodKpi
                                    title={
                                        summary.ytdBasis === 'fiscal'
                                            ? t('Year to date (fiscal)')
                                            : summary.ytdBasis === 'calendar'
                                              ? t('Year to date (calendar)')
                                              : t('Year to date')
                                    }
                                    period={summary.ytd}
                                    currency={summary.currency}
                                />
                                <Kpi
                                    icon={<Flame />}
                                    label={t('Burn and runway')}
                                    value={
                                        summary.runwayMonths === null
                                            ? t('Profitable')
                                            : t(':n months', {
                                                  n: summary.runwayMonths,
                                              })
                                    }
                                    valueClassName={
                                        summary.runwayMonths === null
                                            ? 'text-positive'
                                            : Number(summary.runwayMonths) < 6
                                              ? 'text-negative'
                                              : undefined
                                    }
                                >
                                    <p className="text-sm text-muted-foreground">
                                        {isZero(summary.burn)
                                            ? t(
                                                  'No net burn over the last three months.',
                                              )
                                            : t(
                                                  'Burning :amount a month (last three months).',
                                                  {
                                                      amount: formatAmount(
                                                          summary.burn,
                                                          summary.currency,
                                                          locale,
                                                          {
                                                              maxDecimals: 0,
                                                              minDecimals: 0,
                                                          },
                                                      ),
                                                  },
                                              )}
                                    </p>
                                </Kpi>
                            </>
                        )}
                    </div>
                )}

                <section className="space-y-3">
                    <h2 className="eyebrow">{t('Needs attention')}</h2>
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                        {tasks.payrollDue !== undefined && (
                            <Task
                                icon={<Banknote />}
                                title={t('Payroll due')}
                                href={payroll.index().url}
                                note={
                                    (tasks.payrollToApprove ?? 0) > 0
                                        ? t(':n waiting for approval', {
                                              n: tasks.payrollToApprove ?? 0,
                                          })
                                        : undefined
                                }
                            >
                                {tasks.payrollDue.length === 0 ? (
                                    <span className="text-muted-foreground">
                                        {t('Nothing to pay.')}
                                    </span>
                                ) : (
                                    <span className="flex flex-col">
                                        {tasks.payrollDue.map((d) => (
                                            <Money
                                                key={d.currency}
                                                value={d.amount}
                                                currency={d.currency}
                                                tone="none"
                                            />
                                        ))}
                                    </span>
                                )}
                            </Task>
                        )}
                        {tasks.awaitingSignature !== undefined && (
                            <Task
                                icon={<FileSignature />}
                                title={t('Awaiting signature')}
                                href={
                                    agreements.index({
                                        query: { status: 'sent' },
                                    }).url
                                }
                                note={
                                    (tasks.expiringSoon ?? 0) > 0
                                        ? t(':n expiring within 30 days', {
                                              n: tasks.expiringSoon ?? 0,
                                          })
                                        : undefined
                                }
                                warn={(tasks.expiringSoon ?? 0) > 0}
                            >
                                {tasks.awaitingSignature}
                            </Task>
                        )}
                        {tasks.walletInbox !== undefined && (
                            <Task
                                icon={<Inbox />}
                                title={t('Wallet inbox')}
                                href={financeWallets.inbox().url}
                            >
                                {tasks.walletInbox === 0 ? (
                                    <span className="text-muted-foreground">
                                        {t('All booked.')}
                                    </span>
                                ) : (
                                    t(':n to categorise', {
                                        n: tasks.walletInbox,
                                    })
                                )}
                            </Task>
                        )}
                        {stats.entities !== null && (
                            <Task
                                icon={<Building2 />}
                                title={t('Entities')}
                                href={entities.index().url}
                            >
                                {stats.entities}
                            </Task>
                        )}
                        {stats.users !== null && (
                            <Task
                                icon={<Users />}
                                title={t('Active users')}
                                href={users.index().url}
                            >
                                {stats.users}
                            </Task>
                        )}
                    </div>
                </section>

                <section className="flex flex-wrap items-center gap-x-3 gap-y-2 surface px-4 py-3">
                    <span className="flex items-center gap-2 text-sm font-medium">
                        <ShieldCheck className="size-4 text-muted-foreground" />
                        {t('Your access')}
                    </span>
                    {myRoles.length === 0 && (
                        <span className="text-sm text-muted-foreground">
                            {t('No roles assigned yet.')}
                        </span>
                    )}
                    {myRoles.map((r, i) => (
                        <Badge key={i} variant="secondary">
                            {r.role}
                            <span className="text-muted-foreground">
                                {r.entity ?? t('All entities')}
                            </span>
                        </Badge>
                    ))}
                </section>
            </div>
        </>
    );
}

function Kpi({
    icon,
    label,
    value,
    valueClassName,
    href,
    note,
    children,
}: {
    icon: ReactNode;
    label: string;
    value: ReactNode;
    valueClassName?: string;
    href?: string;
    note?: string;
    children?: ReactNode;
}) {
    const figure = (
        <span
            className={cn(
                'text-[1.75rem] leading-tight font-semibold tracking-[-0.02em] tabular-nums',
                valueClassName,
            )}
        >
            {value}
        </span>
    );

    return (
        <div className="flex flex-col gap-4 surface p-5">
            <div className="flex items-center justify-between gap-2">
                <span className="eyebrow">{label}</span>
                <span className="flex size-7 items-center justify-center rounded-lg bg-accent text-accent-foreground [&>svg]:size-4">
                    {icon}
                </span>
            </div>
            <div className="space-y-1">
                {href ? (
                    <Link
                        href={href}
                        className="group inline-flex items-start gap-1"
                    >
                        {figure}
                        <ArrowUpRight
                            aria-hidden
                            className="mt-1 size-4 text-muted-foreground opacity-0 transition-opacity group-hover:opacity-100"
                        />
                    </Link>
                ) : (
                    figure
                )}
                {note && <p className="text-xs text-warning">{note}</p>}
            </div>
            {children && <div className="mt-auto">{children}</div>}
        </div>
    );
}

function PeriodKpi({
    title,
    period,
    currency,
}: {
    title: string;
    period: Period;
    currency: string;
}) {
    const { t, locale } = useTrans();
    const largest = Math.max(
        Math.abs(Number(period.revenue)),
        Math.abs(Number(period.costs)),
    );
    const whole = { maxDecimals: 0, minDecimals: 0 };

    return (
        <Kpi
            icon={<TrendingUp />}
            label={title}
            href={pnl.index().url}
            value={<Money value={period.net} currency={currency} {...whole} />}
            note={
                period.unmapped
                    ? t('Includes amounts not mapped to a P&L line.')
                    : undefined
            }
        >
            <dl className="space-y-2 text-xs">
                <Flow
                    label={t('Revenue')}
                    value={period.revenue}
                    currency={currency}
                    width={share(period.revenue, largest)}
                    className="bg-positive"
                />
                <Flow
                    label={t('Costs')}
                    value={period.costs}
                    currency={currency}
                    width={share(period.costs, largest)}
                    className="bg-negative/80"
                />
            </dl>
            {period.budgetNet !== null && (
                <p className="mt-3 border-t pt-3 text-xs text-muted-foreground">
                    {t('Budget :amount', {
                        amount: formatAmount(
                            period.budgetNet,
                            currency,
                            locale,
                            whole,
                        ),
                    })}
                </p>
            )}
        </Kpi>
    );
}

function Flow({
    label,
    value,
    currency,
    width,
    className,
}: {
    label: string;
    value: string;
    currency: string;
    width: number;
    className: string;
}) {
    return (
        <div className="space-y-1">
            <div className="flex justify-between gap-2">
                <dt className="text-muted-foreground">{label}</dt>
                <dd>
                    <Money
                        value={value}
                        currency={currency}
                        hideCurrency
                        tone="none"
                        maxDecimals={0}
                        minDecimals={0}
                    />
                </dd>
            </div>
            <Bar value={width} className={className} />
        </div>
    );
}

function Bar({ value, className }: { value: number; className: string }) {
    return (
        <div
            className="h-1.5 overflow-hidden rounded-full bg-muted"
            aria-hidden
        >
            <div
                className={cn('h-full rounded-full', className)}
                style={{ width: `${value}%` }}
            />
        </div>
    );
}

function Task({
    icon,
    title,
    href,
    note,
    warn = false,
    children,
}: {
    icon: ReactNode;
    title: string;
    href: string;
    note?: string;
    warn?: boolean;
    children: ReactNode;
}) {
    return (
        <Link
            href={href}
            className="group flex flex-col gap-2 surface p-4 transition-[box-shadow,border-color] hover:border-primary/30 hover:shadow-md"
        >
            <span className="flex items-center gap-2 text-sm text-muted-foreground [&>svg]:size-4">
                {icon}
                {title}
                <ArrowUpRight
                    aria-hidden
                    className="ms-auto opacity-0 transition-opacity group-hover:opacity-100"
                />
            </span>
            <span className="text-lg font-semibold tabular-nums">
                {children}
            </span>
            {note && (
                <span
                    className={cn(
                        'text-xs',
                        warn ? 'text-warning' : 'text-muted-foreground',
                    )}
                >
                    {note}
                </span>
            )}
        </Link>
    );
}

Dashboard.layout = {
    breadcrumbs: [{ title: 'Dashboard', href: dashboard() }],
};
