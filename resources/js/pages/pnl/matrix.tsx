import { Head, Link } from '@inertiajs/react';
import { Money } from '@/components/money';
import { PageHeader } from '@/components/admin/page-header';
import {
    filterQuery,
    PnlFilterBar,
    type PnlFilterProps,
} from '@/components/pnl/filters';
import { RatesUsed, type RateUsed } from '@/components/pnl/rates-used';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import { isZero } from '@/lib/money';
import pnl from '@/routes/pnl';

type Props = PnlFilterProps & {
    matrix: {
        columns: { id: number | string; label: string }[];
        rows: {
            id: number | null;
            code: string;
            name: string;
            kind: string;
            values: string[];
        }[];
        currency: string;
        missingRates: string[];
        rates: RateUsed[];
    };
};

export default function PnlMatrix({ matrix, ...filterProps }: Props) {
    const { t, locale } = useTrans();
    const { filters } = filterProps;

    return (
        <>
            <Head title={t('P&L by entity')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('P&L by entity')}
                    description={t(':from – :to, in :currency', {
                        from: formatDate(filters.from, locale),
                        to: formatDate(filters.to, locale),
                        currency: matrix.currency,
                    })}
                />
                <PnlFilterBar
                    url={pnl.matrix().url}
                    {...filterProps}
                    showEntity={false}
                    exportUrl={pnl.export.url({
                        query: {
                            ...filterQuery(filters),
                            entity: 'all',
                            view: 'matrix',
                        },
                    })}
                />
                {matrix.missingRates.length > 0 && (
                    <Alert variant="destructive">
                        <AlertDescription>
                            {t('Missing exchange rates (left out): :rates', {
                                rates: matrix.missingRates.join(', '),
                            })}
                        </AlertDescription>
                    </Alert>
                )}
                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Line')}</TableHead>
                                {matrix.columns.map((c) => (
                                    <TableHead
                                        key={c.id}
                                        className="text-right whitespace-nowrap"
                                    >
                                        {c.label}
                                    </TableHead>
                                ))}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {matrix.rows.map((r) => (
                                <TableRow
                                    key={r.code}
                                    className={
                                        r.kind === 'subtotal'
                                            ? 'bg-muted/50 font-semibold'
                                            : ''
                                    }
                                >
                                    <TableCell className="whitespace-nowrap">
                                        {r.name}
                                    </TableCell>
                                    {r.values.map((v, i) => {
                                        const col = matrix.columns[i];
                                        const drillable =
                                            r.kind !== 'subtotal' &&
                                            typeof col.id === 'number' &&
                                            !isZero(v);

                                        return (
                                            <TableCell
                                                key={i}
                                                className={`text-right tabular-nums ${col.id === 'total' ? 'font-medium' : ''} ${col.id === 'elimination' ? 'text-muted-foreground' : ''}`}
                                            >
                                                {drillable ? (
                                                    <Link
                                                        href={pnl.drill.url({
                                                            query: {
                                                                ...filterQuery(
                                                                    filters,
                                                                ),
                                                                entity: 'all',
                                                                cell_entity:
                                                                    col.id,
                                                                line:
                                                                    r.id ??
                                                                    'unmapped',
                                                            },
                                                        })}
                                                        className="hover:underline"
                                                    >
                                                        <Money
                                                            value={v}
                                                            tone={
                                                                r.kind ===
                                                                'subtotal'
                                                                    ? 'auto'
                                                                    : 'none'
                                                            }
                                                        />
                                                    </Link>
                                                ) : isZero(v) ? (
                                                    '—'
                                                ) : (
                                                    <Money
                                                        value={v}
                                                        tone={
                                                            r.kind ===
                                                            'subtotal'
                                                                ? 'auto'
                                                                : 'none'
                                                        }
                                                    />
                                                )}
                                            </TableCell>
                                        );
                                    })}
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
                <RatesUsed rates={matrix.rates} />
            </div>
        </>
    );
}

PnlMatrix.layout = {
    breadcrumbs: [{ title: 'P&L by entity', href: pnl.matrix() }],
};
