import { Fragment } from 'react';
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

type Amounts = { actual: string; prior: string };

export type FinancingSummary = Amounts & {
    groups: (Amounts & {
        key: 'owners' | 'loans' | 'people' | 'opening';
        items: (Amounts & { code: string; name: string })[];
    })[];
    missingRates: string[];
};

/**
 * Owners' money, loans, people paying from their own pocket: money in that
 * funds the business but is not income, so the P&L leaves it out.
 */
export function Financing({
    summary,
    currency,
}: {
    summary: FinancingSummary;
    currency: string;
}) {
    const { t } = useTrans();
    if (summary.groups.length === 0) {
        return null;
    }
    const labels = {
        owners: t("Owners' money"),
        loans: t('Loans'),
        people: t('Paid by people from their own money'),
        opening: t('Opening balances'),
    };

    return (
        <section className="flex flex-col gap-2">
            <div>
                <h2 className="font-semibold">
                    {t('Financing (not in the P&L)')}
                </h2>
                <p className="text-sm text-pretty text-muted-foreground">
                    {t(
                        'Money put in by owners, lenders and people paying from their own pocket. It funds the business but is not income, so the P&L above leaves it out. Negative: paid back or distributed.',
                    )}
                </p>
            </div>
            <div className="surface overflow-x-auto">
                <Table>
                    <TableHeader>
                        <TableRow>
                            <TableHead>{currency}</TableHead>
                            <TableHead className="text-right">
                                {t('Actual')}
                            </TableHead>
                            <TableHead className="text-right">
                                {t('Prior year')}
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {summary.groups.map((g) => (
                            <Fragment key={g.key}>
                                <TableRow className="bg-muted/40 font-medium hover:bg-muted/40">
                                    <TableCell>{labels[g.key]}</TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        <Money value={g.actual} />
                                    </TableCell>
                                    <TableCell className="text-right text-muted-foreground tabular-nums">
                                        <Money value={g.prior} />
                                    </TableCell>
                                </TableRow>
                                {g.items.map((i) => (
                                    <TableRow key={`${i.code}|${i.name}`}>
                                        <TableCell className="pl-6">
                                            {i.code && (
                                                <span className="mr-2 font-mono text-xs text-muted-foreground">
                                                    {i.code}
                                                </span>
                                            )}
                                            {i.name}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            <Money value={i.actual} />
                                        </TableCell>
                                        <TableCell className="text-right text-muted-foreground tabular-nums">
                                            <Money value={i.prior} />
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </Fragment>
                        ))}
                        <TableRow className="border-t-2 font-semibold">
                            <TableCell>{t('Total financing')}</TableCell>
                            <TableCell className="text-right tabular-nums">
                                <Money value={summary.actual} />
                            </TableCell>
                            <TableCell className="text-right text-muted-foreground tabular-nums">
                                <Money value={summary.prior} />
                            </TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
            </div>
        </section>
    );
}
