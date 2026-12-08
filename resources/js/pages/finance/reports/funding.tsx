import { Head } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import {
    MissingRates,
    OverviewFilters,
    type OverviewEntityProps,
} from '@/components/finance/overview-filters';
import { Money } from '@/components/money';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { formatDate, formatMonth } from '@/lib/intl';
import reports from '@/routes/finance/reports';

type Group = {
    total: string;
    items: { code: string; name: string; amount: string }[];
};

type Props = OverviewEntityProps & {
    report: {
        currency: string;
        groups: Record<
            | 'owners'
            | 'loans'
            | 'people'
            | 'opening'
            | 'revenue'
            | 'costs'
            | 'fx',
            Group
        >;
        funding: string;
        income: string;
        spent: string;
        net: string;
        cash: {
            start: string;
            end: string;
            complete: boolean;
            accounts: {
                name: string;
                entity: string | null;
                currency: string;
                native: string;
                value: string | null;
            }[];
        };
        burn: string;
        burnPeriod: { from: string; to: string };
        runway: string | null;
        monthly: {
            month: string;
            funding: string;
            revenue: string;
            costs: string;
            net: string;
        }[];
        missingRates: string[];
    };
    filters: { entity: number | 'all'; from: string; to: string };
};

export default function Funding({
    report,
    filters,
    entities,
    canConsolidate,
    currency,
}: Props) {
    const { t, locale } = useTrans();
    const c = report.currency;

    const sources: {
        key: keyof Props['report']['groups'];
        label: string;
        hint: string;
    }[] = [
        {
            key: 'owners',
            label: t("Owners' money"),
            hint: t('Share capital and contributions, less distributions'),
        },
        {
            key: 'loans',
            label: t('Loans'),
            hint: t('From shareholders and others, less repayments'),
        },
        {
            key: 'people',
            label: t('Paid by people from their own money'),
            hint: t(
                'Company costs paid from a personal card or wallet, less what was paid back',
            ),
        },
        {
            key: 'opening',
            label: t('Opening balances'),
            hint: t('What the books started with'),
        },
        {
            key: 'revenue',
            label: t('Income'),
            hint: t('Revenue and other income'),
        },
    ];

    return (
        <>
            <Head title={t('Funding')} />
            <div className="flex max-w-6xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Funding')}
                    description={t(
                        'Where the money came from, what it was spent on, and how long the cash lasts.',
                    )}
                />
                <OverviewFilters
                    url={reports.funding().url}
                    query={filters}
                    entities={entities}
                    canConsolidate={canConsolidate}
                    currency={currency}
                    allTime
                />

                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <Stat
                        label={t('Money in')}
                        value={report.funding}
                        currency={c}
                        note={t('Funding, without income')}
                    />
                    <Stat
                        label={t('Income')}
                        value={report.income}
                        currency={c}
                    />
                    <Stat
                        label={t('Spent')}
                        value={report.spent}
                        currency={c}
                        note={t('All costs, exchange differences included')}
                    />
                    <Stat
                        label={t('Cash now')}
                        value={report.cash.end}
                        currency={c}
                        note={
                            <>
                                {t('On :date:', {
                                    date: formatDate(filters.from, locale),
                                })}{' '}
                                <Money
                                    value={report.cash.start}
                                    currency={c}
                                    tone="none"
                                />
                            </>
                        }
                    />
                </div>

                <div className="grid gap-3 sm:grid-cols-2">
                    <Stat
                        label={t('Monthly burn')}
                        value={report.burn}
                        currency={c}
                        note={t('Average costs of :from – :to', {
                            from: formatDate(report.burnPeriod.from, locale),
                            to: formatDate(report.burnPeriod.to, locale),
                        })}
                    />
                    <div className="flex flex-col gap-1 surface p-4">
                        <span className="text-sm text-muted-foreground">
                            {t('Runway')}
                        </span>
                        <span className="text-2xl font-medium tracking-tight tabular-nums">
                            {report.runway !== null
                                ? t(':n months', { n: report.runway })
                                : '—'}
                        </span>
                        <span className="text-xs text-muted-foreground">
                            {t(
                                'Cash now divided by the monthly burn, if income stopped',
                            )}
                        </span>
                    </div>
                </div>

                <div className="grid gap-4 lg:grid-cols-2">
                    <section className="flex flex-col gap-4 surface p-4">
                        <h2 className="font-semibold">
                            {t('Where the money came from')}
                        </h2>
                        {sources.map((s) => (
                            <GroupList
                                key={s.key}
                                label={s.label}
                                hint={s.hint}
                                group={report.groups[s.key]}
                                currency={c}
                            />
                        ))}
                    </section>
                    <section className="flex flex-col gap-4 surface p-4">
                        <h2 className="font-semibold">
                            {t('What it was spent on')}
                        </h2>
                        <GroupList
                            label={t('Costs')}
                            hint={t('By category')}
                            group={report.groups.costs}
                            currency={c}
                        />
                        <GroupList
                            label={t('Exchange differences and revaluation')}
                            hint={t('Gains read negative')}
                            group={report.groups.fx}
                            currency={c}
                        />
                    </section>
                </div>

                {report.monthly.length > 0 && (
                    <section className="flex flex-col gap-2">
                        <h2 className="font-semibold">{t('By month')}</h2>
                        <div className="surface overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('Month')}</TableHead>
                                        <TableHead className="text-right">
                                            {t('Money in')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t('Income')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t('Spent')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t('Net')}
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {report.monthly.map((m) => (
                                        <TableRow key={m.month}>
                                            <TableCell className="whitespace-nowrap">
                                                {formatMonth(m.month, locale)}
                                            </TableCell>
                                            <TableCell className="text-right">
                                                <Money
                                                    value={m.funding}
                                                    tone="none"
                                                />
                                            </TableCell>
                                            <TableCell className="text-right">
                                                <Money
                                                    value={m.revenue}
                                                    tone="none"
                                                />
                                            </TableCell>
                                            <TableCell className="text-right">
                                                <Money
                                                    value={m.costs}
                                                    tone="none"
                                                />
                                            </TableCell>
                                            <TableCell className="text-right font-medium">
                                                <Money
                                                    value={m.net}
                                                    tone="flow"
                                                />
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                    <TableRow className="font-semibold">
                                        <TableCell>{t('Total')}</TableCell>
                                        <TableCell className="text-right">
                                            <Money
                                                value={report.funding}
                                                tone="none"
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Money
                                                value={report.income}
                                                tone="none"
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Money
                                                value={report.spent}
                                                tone="none"
                                            />
                                        </TableCell>
                                        <TableCell className="text-right">
                                            <Money
                                                value={report.net}
                                                tone="flow"
                                            />
                                        </TableCell>
                                    </TableRow>
                                </TableBody>
                            </Table>
                        </div>
                    </section>
                )}

                {report.cash.accounts.length > 0 && (
                    <section className="flex flex-col gap-2">
                        <h2 className="font-semibold">
                            {t('Cash now, by account')}
                        </h2>
                        <div className="surface overflow-x-auto">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>{t('Account')}</TableHead>
                                        <TableHead className="text-right">
                                            {t('Balance')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {c}
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {report.cash.accounts.map((a, i) => (
                                        <TableRow key={i}>
                                            <TableCell>
                                                {a.name}
                                                {filters.entity === 'all' &&
                                                    a.entity && (
                                                        <span className="ml-2 font-mono text-xs text-muted-foreground">
                                                            {a.entity}
                                                        </span>
                                                    )}
                                            </TableCell>
                                            <TableCell className="text-right">
                                                <Money
                                                    value={a.native}
                                                    currency={a.currency}
                                                />
                                            </TableCell>
                                            <TableCell className="text-right">
                                                {a.value !== null ? (
                                                    <Money value={a.value} />
                                                ) : (
                                                    '—'
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    </section>
                )}

                <p className="text-xs text-pretty text-muted-foreground">
                    {t(
                        "Money moving between our own companies is left out of the holding view. Flows are converted at each month's average rate and cash at the rate of its day, so the figures need not add up to the cent. Only posted entries count.",
                    )}
                </p>
                <MissingRates rates={report.missingRates} />
            </div>
        </>
    );
}

function Stat({
    label,
    value,
    currency,
    note,
}: {
    label: string;
    value: string;
    currency: string;
    note?: ReactNode;
}) {
    return (
        <div className="flex flex-col gap-1 surface p-4">
            <span className="text-sm text-muted-foreground">{label}</span>
            <span className="text-2xl font-medium tracking-tight">
                <Money value={value} currency={currency} tone="none" />
            </span>
            {note && (
                <span className="text-xs text-muted-foreground">{note}</span>
            )}
        </div>
    );
}

function GroupList({
    label,
    hint,
    group,
    currency,
}: {
    label: string;
    hint: string;
    group: Group;
    currency: string;
}) {
    if (group.items.length === 0) {
        return null;
    }

    return (
        <div className="flex flex-col gap-1">
            <div className="flex items-baseline justify-between gap-4">
                <div>
                    <div className="font-medium">{label}</div>
                    <div className="text-xs text-muted-foreground">{hint}</div>
                </div>
                <Money
                    value={group.total}
                    currency={currency}
                    className="font-medium"
                />
            </div>
            <dl className="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1 border-l pl-3 text-sm">
                {group.items.map((i) => (
                    <div key={i.code + i.name} className="contents">
                        <dt className="text-muted-foreground">
                            {i.code && (
                                <span className="mr-1 font-mono text-xs">
                                    {i.code}
                                </span>
                            )}
                            {i.name}
                        </dt>
                        <dd className="text-right">
                            <Money value={i.amount} />
                        </dd>
                    </div>
                ))}
            </dl>
        </div>
    );
}
