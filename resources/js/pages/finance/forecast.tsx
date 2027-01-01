import { Head, Link, router } from '@inertiajs/react';
import { Fragment, type ReactNode } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import {
    MissingRates,
    OverviewFilters,
    type OverviewEntityProps,
} from '@/components/finance/overview-filters';
import { Money } from '@/components/money';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useModules } from '@/hooks/use-modules';
import { useTrans } from '@/hooks/use-trans';
import { formatDate, formatMonth } from '@/lib/intl';
import { forecast } from '@/routes/finance';
import commitments from '@/routes/finance/commitments';
import payroll from '@/routes/payroll';

type Item = {
    label: string;
    detail: string | null;
    entity: string;
    currency: string;
    amount: string;
    everyMonths: number;
    valued: boolean;
    columns: Record<string, string>;
    total: string;
};

type Section = {
    key: 'income' | 'payroll' | 'recurring';
    items: Item[];
    columns: Record<string, string>;
    total: string;
};

type Props = OverviewEntityProps & {
    report: {
        currency: string;
        months: string[];
        asOf: string;
        sections: Section[];
        income: Record<string, string>;
        expenses: Record<string, string>;
        net: Record<string, string>;
        cash: Record<string, string>;
        totals: {
            income: string;
            expenses: string;
            net: string;
            monthlyExpenses: string;
        };
        cashStart: string;
        cashComplete: boolean;
        runsOut: string | null;
        manual: { name: string; title: string; entity: string }[];
        payrollHidden: string[];
        missingRates: string[];
    };
    filters: { entity: number | 'all'; months: number };
};

const HORIZONS = [3, 6, 12, 24];

export default function Forecast({
    report,
    filters,
    entities,
    canConsolidate,
    currency,
}: Props) {
    const { t, locale } = useTrans();
    const on = useModules();
    const c = report.currency;
    const consolidated = filters.entity === 'all';
    const months = report.months;
    const last = months[months.length - 1];
    const titles: Record<Section['key'], string> = {
        income: t('Recurring income'),
        payroll: t('Payroll'),
        recurring: t('Recurring payments'),
    };
    const empty = report.sections.every((s) => s.items.length === 0);

    return (
        <>
            <Head title={t('Forecast')} />
            <div className="flex max-w-7xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Forecast')}
                    description={t(
                        'What the coming months will cost and bring in, from recurring payments and pay records.',
                    )}
                />
                <OverviewFilters
                    url={forecast().url}
                    query={filters}
                    entities={entities}
                    canConsolidate={canConsolidate}
                    currency={currency}
                    dates={false}
                >
                    <div className="flex flex-wrap gap-1">
                        {HORIZONS.map((n) => (
                            <Button
                                key={n}
                                size="sm"
                                variant={
                                    filters.months === n ? 'secondary' : 'ghost'
                                }
                                onClick={() =>
                                    router.get(
                                        forecast().url,
                                        { entity: filters.entity, months: n },
                                        {
                                            preserveState: true,
                                            preserveScroll: true,
                                            replace: true,
                                        },
                                    )
                                }
                            >
                                {t(':n months', { n })}
                            </Button>
                        ))}
                    </div>
                </OverviewFilters>

                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <Stat
                        label={t('Cash now')}
                        value={report.cashStart}
                        currency={c}
                        note={t('On :date', {
                            date: formatDate(report.asOf, locale),
                        })}
                    />
                    <Stat
                        label={t('Planned costs per month')}
                        value={report.totals.monthlyExpenses}
                        currency={c}
                        note={t('Average over the period')}
                    />
                    <Stat
                        label={t('Planned income')}
                        value={report.totals.income}
                        currency={c}
                        note={t('Recurring income over the period')}
                    />
                    {last && (
                        <Stat
                            label={t('Cash at the end of :month', {
                                month: formatMonth(last, locale),
                            })}
                            value={report.cash[last]}
                            currency={c}
                            note={
                                report.runsOut
                                    ? t('Runs out in :month', {
                                          month: formatMonth(
                                              report.runsOut,
                                              locale,
                                          ),
                                      })
                                    : t('If nothing else comes in or goes out')
                            }
                            warn={report.runsOut !== null}
                        />
                    )}
                </div>

                {empty ? (
                    <p className="text-sm text-pretty text-muted-foreground">
                        {t(
                            'Nothing planned yet. Add recurring payments or pay records to see the coming months.',
                        )}{' '}
                        {on('commitments') && (
                            <Link
                                href={commitments.index()}
                                className="underline underline-offset-4"
                            >
                                {t('Add a commitment')}
                            </Link>
                        )}
                    </p>
                ) : (
                    <div className="surface overflow-x-auto">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead className="sticky left-0 z-10 min-w-64 bg-card">
                                        {c}
                                    </TableHead>
                                    {months.map((m) => (
                                        <TableHead
                                            key={m}
                                            className="text-right whitespace-nowrap"
                                        >
                                            {formatMonth(m, locale)}
                                        </TableHead>
                                    ))}
                                    <TableHead className="text-right">
                                        {t('Total')}
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {report.sections.map((s) =>
                                    s.items.length === 0 ? null : (
                                        <Fragment key={s.key}>
                                            <Row
                                                label={titles[s.key]}
                                                columns={s.columns}
                                                total={s.total}
                                                months={months}
                                                className="bg-muted/40 font-medium hover:bg-muted/40"
                                            />
                                            {s.items.map((i, n) => (
                                                <Row
                                                    key={n}
                                                    label={
                                                        <ItemLabel
                                                            item={i}
                                                            consolidated={
                                                                consolidated
                                                            }
                                                        />
                                                    }
                                                    columns={i.columns}
                                                    total={i.total}
                                                    months={months}
                                                    indent
                                                />
                                            ))}
                                        </Fragment>
                                    ),
                                )}
                                <Row
                                    label={t('Income')}
                                    columns={report.income}
                                    total={report.totals.income}
                                    months={months}
                                    className="border-t-2"
                                />
                                <Row
                                    label={t('Costs')}
                                    columns={report.expenses}
                                    total={report.totals.expenses}
                                    months={months}
                                />
                                <Row
                                    label={t('Net')}
                                    columns={report.net}
                                    total={report.totals.net}
                                    months={months}
                                    className="font-medium"
                                    tone="flow"
                                />
                                <Row
                                    label={t('Cash at the end of the month')}
                                    columns={report.cash}
                                    months={months}
                                    className="font-semibold"
                                    tone="auto"
                                />
                            </TableBody>
                        </Table>
                    </div>
                )}

                {report.manual.length > 0 && (
                    <section className="flex flex-col gap-1 text-sm">
                        <h2 className="font-medium">
                            {t('Not in the forecast: pay entered each month')}
                        </h2>
                        <p className="text-pretty text-muted-foreground">
                            {t(
                                'Hourly, daily or per-deliverable pay is only known when the payroll is drafted.',
                            )}
                        </p>
                        <ul className="list-disc pl-5">
                            {report.manual.map((m, i) => (
                                <li key={i}>
                                    {m.name}
                                    <span className="text-muted-foreground">
                                        {' '}
                                        · {m.title}
                                        {consolidated && ` · ${m.entity}`}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}

                {report.payrollHidden.length > 0 && (
                    <p className="text-sm text-muted-foreground">
                        {t(
                            'Payroll is left out for :entities: you cannot see pay there.',
                            { entities: report.payrollHidden.join(', ') },
                        )}
                    </p>
                )}

                <p className="text-xs text-pretty text-muted-foreground">
                    {t(
                        'Built from active recurring payments (each on its date) and pay records (prorated like the payroll draft), at today’s rates. Employer taxes, one-off costs, drafts and unpaid bills are not included. Months whose payroll is already paid are skipped.',
                    )}{' '}
                    {on('commitments') && (
                        <Link
                            href={commitments.index()}
                            className="underline underline-offset-4"
                        >
                            {t('Recurring payments')}
                        </Link>
                    )}
                    {on('commitments') && on('payroll') && ' · '}
                    {on('payroll') && (
                        <Link
                            href={payroll.index()}
                            className="underline underline-offset-4"
                        >
                            {t('Payroll')}
                        </Link>
                    )}
                </p>
                <MissingRates rates={report.missingRates} />
            </div>
        </>
    );
}

function ItemLabel({
    item,
    consolidated,
}: {
    item: Item;
    consolidated: boolean;
}) {
    const { t } = useTrans();
    const every =
        item.everyMonths === 1
            ? t('monthly')
            : item.everyMonths === 3
              ? t('quarterly')
              : item.everyMonths === 12
                ? t('yearly')
                : t('every :n months', { n: item.everyMonths });

    return (
        <div className="flex flex-col">
            <span>
                {item.label}
                {consolidated && (
                    <span className="ml-2 font-mono text-xs text-muted-foreground">
                        {item.entity}
                    </span>
                )}
            </span>
            <span className="text-xs text-muted-foreground">
                {item.detail && `${item.detail} · `}
                <Money
                    value={item.amount}
                    currency={item.currency}
                    tone="none"
                />{' '}
                {every}
                {!item.valued && ` · ${t('no exchange rate')}`}
            </span>
        </div>
    );
}

function Row({
    label,
    columns,
    total,
    months,
    className,
    indent = false,
    tone = 'none',
}: {
    label: ReactNode;
    columns: Record<string, string>;
    total?: string;
    months: string[];
    className?: string;
    indent?: boolean;
    tone?: 'none' | 'flow' | 'auto';
}) {
    return (
        <TableRow className={className}>
            <TableCell
                className={`sticky left-0 z-10 bg-card ${indent ? 'pl-6' : ''}`}
            >
                {label}
            </TableCell>
            {months.map((m) => (
                <TableCell key={m} className="text-right whitespace-nowrap">
                    <Money value={columns[m] ?? '0'} tone={tone} />
                </TableCell>
            ))}
            <TableCell className="text-right whitespace-nowrap">
                {total !== undefined && <Money value={total} tone={tone} />}
            </TableCell>
        </TableRow>
    );
}

function Stat({
    label,
    value,
    currency,
    note,
    warn = false,
}: {
    label: string;
    value: string;
    currency: string;
    note?: string;
    warn?: boolean;
}) {
    return (
        <div className="flex flex-col gap-1 surface p-4">
            <span className="text-sm text-muted-foreground">{label}</span>
            <span
                className={`text-2xl font-medium tracking-tight ${warn ? 'text-destructive' : ''}`}
            >
                <Money value={value} currency={currency} tone="none" />
            </span>
            {note && (
                <span
                    className={`text-xs ${warn ? 'text-destructive' : 'text-muted-foreground'}`}
                >
                    {note}
                </span>
            )}
        </div>
    );
}
