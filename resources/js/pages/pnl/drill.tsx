import { Head, Link } from '@inertiajs/react';
import { Money } from '@/components/money';
import { PageHeader } from '@/components/admin/page-header';
import { filterQuery, type PnlFilterProps } from '@/components/pnl/filters';
import { RatesUsed, type RateUsed } from '@/components/pnl/rates-used';
import { Button } from '@/components/ui/button';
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
import transactions from '@/routes/finance/transactions';
import pnl from '@/routes/pnl';

type Props = PnlFilterProps & {
    line: string;
    lineType: 'revenue' | 'expense';
    reportingCurrency: string | null;
    truncated: boolean;
    rates: RateUsed[];
    rows: {
        entryId: number;
        number: string | null;
        date: string;
        description: string | null;
        account: string;
        entity: string;
        currency: string;
        amount: string;
        converted: string | null;
    }[];
};

export default function PnlDrill({
    rows,
    filters,
    truncated,
    lineType,
    reportingCurrency,
    rates,
}: Props) {
    const { t, locale } = useTrans();
    const period = {
        from: formatDate(filters.from, locale),
        to: formatDate(filters.to, locale),
    };

    return (
        <>
            <Head title={t('P&L details')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('P&L details')}
                    description={
                        lineType === 'expense'
                            ? t(
                                  ':from – :to. Positive = cost, negative = cost reduction.',
                                  period,
                              )
                            : t(
                                  ':from – :to. Positive = income, negative = cost.',
                                  period,
                              )
                    }
                    actions={
                        <Button variant="outline" asChild>
                            <Link
                                href={pnl.index({
                                    query: filterQuery(filters),
                                })}
                            >
                                {t('Back to the P&L')}
                            </Link>
                        </Button>
                    }
                />
                {truncated && (
                    <p className="text-sm text-warning">
                        {t(
                            'Showing the first 1000 lines. Narrow the period to see the rest.',
                        )}
                    </p>
                )}
                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Date')}</TableHead>
                                <TableHead>{t('Entry')}</TableHead>
                                <TableHead>{t('Account')}</TableHead>
                                <TableHead>{t('Description')}</TableHead>
                                <TableHead className="text-right">
                                    {t('Amount')}
                                </TableHead>
                                {reportingCurrency && (
                                    <TableHead className="text-right">
                                        {t('In :currency', {
                                            currency: reportingCurrency,
                                        })}
                                    </TableHead>
                                )}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={reportingCurrency ? 6 : 5}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No entries.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {rows.map((r, i) => (
                                <TableRow key={i}>
                                    <TableCell className="whitespace-nowrap">
                                        {formatDate(r.date, locale)}
                                    </TableCell>
                                    <TableCell className="whitespace-nowrap">
                                        <Link
                                            href={transactions.show(r.entryId)}
                                            className="hover:underline"
                                        >
                                            {r.number}
                                        </Link>{' '}
                                        <span className="text-xs text-muted-foreground">
                                            {r.entity}
                                        </span>
                                    </TableCell>
                                    <TableCell>{r.account}</TableCell>
                                    <TableCell className="max-w-md truncate">
                                        {r.description}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        <Money
                                            value={r.amount}
                                            currency={r.currency}
                                            signed={true}
                                        />
                                    </TableCell>
                                    {reportingCurrency && (
                                        <TableCell className="text-right tabular-nums">
                                            {r.converted === null ? (
                                                <span className="text-muted-foreground">
                                                    {t('no rate')}
                                                </span>
                                            ) : (
                                                <Money
                                                    value={r.converted}
                                                    currency={reportingCurrency}
                                                    signed={true}
                                                />
                                            )}
                                        </TableCell>
                                    )}
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
                <RatesUsed rates={rates} />
            </div>
        </>
    );
}

PnlDrill.layout = {
    breadcrumbs: [{ title: 'P&L', href: pnl.index() }],
};
