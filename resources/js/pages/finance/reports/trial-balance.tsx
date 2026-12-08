import { Head, Link, router } from '@inertiajs/react';
import { Money } from '@/components/money';
import { Download } from 'lucide-react';
import { PageHeader } from '@/components/admin/page-header';
import { EntityPicker } from '@/components/finance/entity-picker';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { formatNumber, isZero } from '@/lib/money';
import reports from '@/routes/finance/reports';

type Row = {
    accountId: number | null;
    /** P&L before the start date, carried on retained earnings. */
    priorResult?: boolean;
    code: string;
    name: string;
    type: string;
    debitTurnover: string;
    creditTurnover: string;
    balanceDebit: string;
    balanceCredit: string;
};

type Props = {
    entity: { id: number; code: string; name: string; currency: string };
    entities: { id: number; code: string; name: string }[];
    report: {
        rows: Row[];
        totals: { debit: string; credit: string };
        balanced: boolean;
    };
    filters: { asOf: string; from: string | null };
};

export default function TrialBalance({
    entity,
    entities,
    report,
    filters,
}: Props) {
    const { t, locale } = useTrans();
    const query = {
        entity: entity.id,
        as_of: filters.asOf,
        from: filters.from,
    };
    const go = (next: Record<string, string | null>) =>
        router.get(
            reports.trialBalance().url,
            Object.fromEntries(
                Object.entries({ ...query, ...next }).filter(([, v]) => v),
            ),
            { preserveState: true },
        );

    return (
        <>
            <Head title={t('Trial balance')} />
            <div className="flex max-w-5xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Trial balance')}
                    description={t(':entity · amounts in :currency', {
                        entity: entity.name,
                        currency: entity.currency,
                    })}
                    actions={
                        <Button variant="outline" asChild>
                            <a
                                href={
                                    reports.trialBalance({
                                        query: {
                                            ...query,
                                            format: 'csv',
                                        } as Record<string, string | number>,
                                    }).url
                                }
                            >
                                <Download />
                                CSV
                            </a>
                        </Button>
                    }
                />
                <div className="flex flex-wrap items-end gap-4">
                    <EntityPicker
                        entities={entities}
                        value={entity.id}
                        url={reports.trialBalance().url}
                        query={{ as_of: filters.asOf, from: filters.from }}
                    />
                    <div className="grid gap-1">
                        <Label htmlFor="tb-from" className="text-xs">
                            {t('Income and expenses from')}
                        </Label>
                        <Input
                            id="tb-from"
                            type="date"
                            className="h-9 w-40"
                            value={filters.from ?? ''}
                            onChange={(e) =>
                                go({ from: e.target.value || null })
                            }
                        />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="tb-asof" className="text-xs">
                            {t('As of')}
                        </Label>
                        <Input
                            id="tb-asof"
                            type="date"
                            className="h-9 w-40"
                            value={filters.asOf}
                            onChange={(e) =>
                                e.target.value && go({ as_of: e.target.value })
                            }
                        />
                    </div>
                </div>

                {!report.balanced && (
                    <Alert variant="destructive">
                        <AlertDescription>
                            {t(
                                'The trial balance does not balance. Run the ledger check and contact support.',
                            )}
                        </AlertDescription>
                    </Alert>
                )}

                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Account')}</TableHead>
                                <TableHead className="text-right">
                                    {t('Debit turnover')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('Credit turnover')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('Debit balance')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('Credit balance')}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {report.rows.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('Nothing posted yet.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {report.rows.map((r) => (
                                <TableRow
                                    key={`${r.accountId}-${r.priorResult ? 'prior' : 'own'}`}
                                >
                                    <TableCell>
                                        <Link
                                            href={reports.statement({
                                                query: {
                                                    entity: entity.id,
                                                    account: r.accountId ?? '',
                                                    to: filters.asOf,
                                                    ...(filters.from
                                                        ? { from: filters.from }
                                                        : {}),
                                                },
                                            })}
                                            className="hover:underline"
                                        >
                                            <span className="font-mono text-xs">
                                                {r.code}
                                            </span>{' '}
                                            {r.name}
                                        </Link>
                                    </TableCell>
                                    <TableCell className="text-right text-muted-foreground tabular-nums">
                                        <Money value={r.debitTurnover} />
                                    </TableCell>
                                    <TableCell className="text-right text-muted-foreground tabular-nums">
                                        <Money value={r.creditTurnover} />
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {isZero(r.balanceDebit)
                                            ? ''
                                            : formatNumber(
                                                  r.balanceDebit,
                                                  locale,
                                              )}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {isZero(r.balanceCredit)
                                            ? ''
                                            : formatNumber(
                                                  r.balanceCredit,
                                                  locale,
                                              )}
                                    </TableCell>
                                </TableRow>
                            ))}
                            <TableRow className="font-semibold">
                                <TableCell colSpan={3}>{t('Total')}</TableCell>
                                <TableCell className="text-right tabular-nums">
                                    <Money
                                        value={report.totals.debit}
                                        className="double-rule"
                                    />
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    <Money
                                        value={report.totals.credit}
                                        className="double-rule"
                                    />
                                </TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                </div>
            </div>
        </>
    );
}

TrialBalance.layout = {
    breadcrumbs: [{ title: 'Trial balance', href: reports.trialBalance() }],
};
