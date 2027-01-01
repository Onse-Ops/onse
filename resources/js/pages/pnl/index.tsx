import { Money } from '@/components/money';
import { Head, Link } from '@inertiajs/react';
import { RatesUsed, type RateUsed } from '@/components/pnl/rates-used';
import { Unbooked, type UnbookedSummary } from '@/components/pnl/unbooked';
import { Financing, type FinancingSummary } from '@/components/pnl/financing';
import { AlertTriangle } from 'lucide-react';
import { PageHeader } from '@/components/admin/page-header';
import {
    filterQuery,
    PnlFilterBar,
    type PnlFilterProps,
} from '@/components/pnl/filters';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import { formatDate } from '@/lib/intl';
import { isZero } from '@/lib/money';
import categories from '@/routes/finance/categories';
import pnl from '@/routes/pnl';

export type PnlRow = {
    id: number | null;
    code: string;
    name: string;
    kind: 'line' | 'subtotal';
    type: 'revenue' | 'expense';
    actual: string;
    budget: string | null;
    prior: string;
    variance: string | null;
    variancePct: string | null;
    favorable: boolean | null;
};

type Props = PnlFilterProps & {
    statement: {
        rows: PnlRow[];
        currency: string;
        missingRates: string[];
        rates: RateUsed[];
        unmappedAccounts: number;
    };
    unbooked: UnbookedSummary;
    financing: FinancingSummary;
};

export default function PnlIndex({
    statement,
    unbooked,
    financing,
    ...filterProps
}: Props) {
    const { t, locale } = useTrans();
    const on = useModules();
    const { filters } = filterProps;
    const hasBudget = statement.rows.some((r) => r.budget !== null);
    const n = (v: string | null, tone: 'auto' | 'none' = 'auto') => (
        <Money value={v} tone={tone} />
    );

    return (
        <>
            <Head title={t('P&L')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Profit and loss')}
                    description={t(':from – :to, in :currency', {
                        from: formatDate(filters.from, locale),
                        to: formatDate(filters.to, locale),
                        currency: statement.currency,
                    })}
                />
                <PnlFilterBar
                    url={pnl.index().url}
                    {...filterProps}
                    exportUrl={pnl.export.url({ query: filterQuery(filters) })}
                />

                {statement.unmappedAccounts > 0 && (
                    <Alert>
                        <AlertTriangle />
                        <AlertDescription>
                            <span>
                                {t(
                                    ':n account(s) are not mapped to a P&L line.',
                                    { n: statement.unmappedAccounts },
                                )}{' '}
                                <Link
                                    href={
                                        on('accounting')
                                            ? pnl.structure()
                                            : categories.index()
                                    }
                                    className="underline"
                                >
                                    {t('Map them')}
                                </Link>
                            </span>
                        </AlertDescription>
                    </Alert>
                )}
                {statement.missingRates.length > 0 && (
                    <Alert variant="destructive">
                        <AlertDescription>
                            {t('Missing exchange rates (left out): :rates', {
                                rates: statement.missingRates.join(', '),
                            })}
                        </AlertDescription>
                    </Alert>
                )}

                <div className="max-w-5xl surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Line')}</TableHead>
                                <TableHead className="text-right">
                                    {t('Actual')}
                                </TableHead>
                                {hasBudget && (
                                    <>
                                        <TableHead className="text-right">
                                            {t('Budget')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            {t('Variance')}
                                        </TableHead>
                                        <TableHead className="text-right">
                                            %
                                        </TableHead>
                                    </>
                                )}
                                <TableHead className="text-right">
                                    {t('Prior year')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {statement.rows.map((r, i) => {
                                const subtotal = r.kind === 'subtotal';
                                // The bottom line (net result) gets the
                                // accounting double rule.
                                const total =
                                    subtotal && i === statement.rows.length - 1;
                                const tone =
                                    r.favorable === null || isZero(r.variance)
                                        ? ''
                                        : r.favorable
                                          ? 'text-positive'
                                          : 'text-negative';

                                return (
                                    <TableRow
                                        key={r.code}
                                        className={
                                            subtotal
                                                ? 'border-t border-t-border bg-muted/40 font-semibold'
                                                : ''
                                        }
                                    >
                                        <TableCell
                                            className={subtotal ? '' : 'pl-6'}
                                        >
                                            {r.name}
                                            {r.code === 'unmapped' && (
                                                <AlertTriangle className="ms-1 inline size-3.5 text-warning" />
                                            )}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {total ? (
                                                <span className="double-rule">
                                                    {n(r.actual, 'auto')}
                                                </span>
                                            ) : subtotal || isZero(r.actual) ? (
                                                n(
                                                    r.actual,
                                                    subtotal ? 'auto' : 'none',
                                                )
                                            ) : (
                                                <Link
                                                    href={pnl.drill.url({
                                                        query: {
                                                            ...filterQuery(
                                                                filters,
                                                            ),
                                                            line:
                                                                r.id ??
                                                                'unmapped',
                                                        },
                                                    })}
                                                    className="hover:underline"
                                                >
                                                    {n(
                                                        r.actual,
                                                        subtotal
                                                            ? 'auto'
                                                            : 'none',
                                                    )}
                                                </Link>
                                            )}
                                        </TableCell>
                                        {hasBudget && (
                                            <>
                                                <TableCell className="text-right text-muted-foreground tabular-nums">
                                                    {n(
                                                        r.budget,
                                                        subtotal
                                                            ? 'auto'
                                                            : 'none',
                                                    )}
                                                </TableCell>
                                                <TableCell
                                                    className={`text-right tabular-nums ${tone}`}
                                                >
                                                    {n(r.variance, 'none')}
                                                </TableCell>
                                                <TableCell
                                                    className={`text-right tabular-nums ${tone}`}
                                                >
                                                    {r.variancePct === null
                                                        ? '—'
                                                        : `${r.variancePct}%`}
                                                </TableCell>
                                            </>
                                        )}
                                        <TableCell className="text-right text-muted-foreground tabular-nums">
                                            {n(
                                                r.prior,
                                                subtotal ? 'auto' : 'none',
                                            )}
                                        </TableCell>
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                </div>
                <p className="text-xs text-muted-foreground">
                    {t(
                        'Costs are shown as positive numbers; subtotals are the result. Consolidated figures leave out intercompany revenue and costs.',
                    )}
                </p>
                <Financing summary={financing} currency={statement.currency} />
                <RatesUsed rates={statement.rates} />
                <Unbooked summary={unbooked} currency={statement.currency} />
            </div>
        </>
    );
}

PnlIndex.layout = {
    breadcrumbs: [{ title: 'P&L', href: pnl.index() }],
};
