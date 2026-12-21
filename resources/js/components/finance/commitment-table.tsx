import { Link } from '@inertiajs/react';
import { AlertTriangle, Pencil } from 'lucide-react';
import { Badge } from '@/components/ui/badge';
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
import { formatDate, todayLocal } from '@/lib/intl';
import { formatAmount, isZero } from '@/lib/money';
import commitments from '@/routes/finance/commitments';
import counterparties from '@/routes/finance/counterparties';
import transactions from '@/routes/finance/transactions';

/** One row of App\Commitments\CommitmentList. */
export type CommitmentRow = {
    id: number;
    type: 'expense' | 'income';
    name: string;
    entity: string;
    counterparty: { id: number; name: string } | null;
    category: string;
    amount: string;
    amountMin: string | null;
    amountMax: string | null;
    currency: string;
    everyMonths: number;
    nextDate: string;
    /** Null: converted from a template, nobody has said how it is paid. */
    method: string | null;
    account: string;
    card: { name: string; expiresBeforeNext: boolean } | null;
    graceDays: number;
    responsibles: string[];
    renewsOn: string | null;
    cancelBy: string | null;
    renewalPassed: boolean;
    isActive: boolean;
    finished: boolean;
    createsDrafts: boolean;
    lastEntryId: number | null;
    canManage: boolean;
};

export type CommitmentMonthly = {
    currency: string;
    expense: string;
    income: string;
    missingRates: string[];
};

/** What the active ones come to per month. */
export function CommitmentTotals({ monthly }: { monthly: CommitmentMonthly }) {
    const { t, locale } = useTrans();
    const money = (v: string) => formatAmount(v, monthly.currency, locale);
    const tiles = [
        ...(isZero(monthly.expense)
            ? []
            : [{ label: t('We pay, per month'), value: monthly.expense }]),
        ...(isZero(monthly.income)
            ? []
            : [{ label: t('We receive, per month'), value: monthly.income }]),
    ];
    if (tiles.length === 0 && monthly.missingRates.length === 0) {
        return null;
    }

    return (
        <div className="grid gap-2">
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                {tiles.map((x) => (
                    <div
                        key={x.label}
                        className="flex flex-col gap-1 surface p-4"
                    >
                        <div className="text-sm text-muted-foreground">
                            {x.label}
                        </div>
                        <div className="text-xl font-semibold">
                            {money(x.value)}
                        </div>
                    </div>
                ))}
            </div>
            <p className="text-xs text-muted-foreground">
                {t(
                    'Active commitments at their usual amount, spread per month, in :currency at today’s rates.',
                    { currency: monthly.currency },
                )}
                {monthly.missingRates.length > 0 &&
                    ` ${t('Left out for want of a rate: :currencies.', {
                        currencies: monthly.missingRates.join(', '),
                    })}`}
            </p>
        </div>
    );
}

export function CommitmentTable({
    rows,
    empty,
    showCounterparty = true,
}: {
    rows: CommitmentRow[];
    empty: string;
    showCounterparty?: boolean;
}) {
    const { t, locale } = useTrans();
    const every = (m: number) =>
        ({
            1: t('Monthly'),
            3: t('Quarterly'),
            6: t('Every six months'),
            12: t('Yearly'),
        })[m] ?? String(m);
    const today = todayLocal();

    return (
        <div className="surface">
            <Table>
                <TableHeader>
                    <TableRow>
                        <TableHead>{t('Name')}</TableHead>
                        <TableHead className="text-right">
                            {t('Amount')}
                        </TableHead>
                        <TableHead>{t('Next')}</TableHead>
                        <TableHead>{t('How it is paid')}</TableHead>
                        <TableHead>{t('Looked after by')}</TableHead>
                        <TableHead className="w-12" />
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {rows.length === 0 && (
                        <TableRow>
                            <TableCell
                                colSpan={6}
                                className="py-8 text-center text-muted-foreground"
                            >
                                {empty}
                            </TableCell>
                        </TableRow>
                    )}
                    {rows.map((c) => (
                        <TableRow
                            key={c.id}
                            className={
                                c.isActive ? undefined : 'text-muted-foreground'
                            }
                        >
                            <TableCell>
                                <div className="font-medium">
                                    {c.name}{' '}
                                    {!c.isActive && (
                                        <Badge variant="outline">
                                            {c.finished
                                                ? t('Finished')
                                                : t('Paused')}
                                        </Badge>
                                    )}
                                </div>
                                <div className="text-xs text-muted-foreground">
                                    {showCounterparty && c.counterparty && (
                                        <>
                                            <Link
                                                href={counterparties.show(
                                                    c.counterparty.id,
                                                )}
                                                className="hover:underline"
                                            >
                                                {c.counterparty.name}
                                            </Link>
                                            {' · '}
                                        </>
                                    )}
                                    {c.entity} · {c.category}
                                </div>
                                {c.isActive && c.cancelBy && (
                                    <div className="text-xs text-muted-foreground">
                                        {c.renewalPassed
                                            ? t(
                                                  'Renewal date passed: set the next one',
                                              )
                                            : c.cancelBy >= today
                                              ? t(
                                                    'Renews :date, cancel by :cancel',
                                                    {
                                                        date: formatDate(
                                                            c.renewsOn!,
                                                            locale,
                                                        ),
                                                        cancel: formatDate(
                                                            c.cancelBy,
                                                            locale,
                                                        ),
                                                    },
                                                )
                                              : t(
                                                    'Renews :date, too late to cancel',
                                                    {
                                                        date: formatDate(
                                                            c.renewsOn!,
                                                            locale,
                                                        ),
                                                    },
                                                )}
                                    </div>
                                )}
                            </TableCell>
                            <TableCell className="text-right whitespace-nowrap tabular-nums">
                                {formatAmount(
                                    c.type === 'expense'
                                        ? `-${c.amount}`
                                        : c.amount,
                                    c.currency,
                                    locale,
                                    { signed: true },
                                )}
                                <div className="text-xs text-muted-foreground">
                                    {c.amountMin && c.amountMax
                                        ? `${formatAmount(c.amountMin, null, locale)} – ${formatAmount(c.amountMax, null, locale)} · ${every(c.everyMonths)}`
                                        : every(c.everyMonths)}
                                </div>
                            </TableCell>
                            <TableCell className="whitespace-nowrap">
                                {formatDate(c.nextDate, locale)}
                                {c.createsDrafts && c.lastEntryId && (
                                    <Link
                                        href={transactions.show(c.lastEntryId)}
                                        className="block text-xs text-muted-foreground hover:underline"
                                    >
                                        {t('Last draft')}
                                    </Link>
                                )}
                            </TableCell>
                            <TableCell>
                                {c.method ?? (
                                    <Badge variant="warning">
                                        <AlertTriangle />
                                        {t('Not set')}
                                    </Badge>
                                )}
                                <div className="text-xs text-muted-foreground">
                                    {c.card?.name ?? c.account}
                                </div>
                                {c.isActive && c.card?.expiresBeforeNext && (
                                    <Badge variant="warning">
                                        <AlertTriangle />
                                        {t('Card expires before the next date')}
                                    </Badge>
                                )}
                            </TableCell>
                            <TableCell>
                                {c.responsibles.join(', ') || '—'}
                            </TableCell>
                            <TableCell className="text-right">
                                {c.canManage && (
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        aria-label={t('Edit')}
                                        asChild
                                    >
                                        <Link href={commitments.edit(c.id)}>
                                            <Pencil />
                                        </Link>
                                    </Button>
                                )}
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </div>
    );
}
