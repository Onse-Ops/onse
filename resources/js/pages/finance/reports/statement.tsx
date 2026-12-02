import { Head, Link, router } from '@inertiajs/react';
import { Money } from '@/components/money';
import { Download } from 'lucide-react';
import { PageHeader } from '@/components/admin/page-header';
import { EntityPicker } from '@/components/finance/entity-picker';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import { formatDate } from '@/lib/intl';
import { formatAmount, formatNumber, isZero } from '@/lib/money';
import reports from '@/routes/finance/reports';
import transactions from '@/routes/finance/transactions';
import { Combobox } from '@/components/ui/combobox';

type Line = {
    entryId: number;
    number: string | null;
    date: string;
    type: string;
    description: string | null;
    counterparty: string | null;
    debit: string;
    credit: string;
    amount: string;
    currency: string;
    balance: string;
    nativeBalance: string | null;
};

type Props = {
    entity: { id: number; code: string; name: string; currency: string };
    entities: { id: number; code: string; name: string }[];
    accounts: { id: number; label: string; currency: string | null }[];
    account: { id: number; label: string; currency: string | null } | null;
    report: {
        opening: string;
        openingNative: string | null;
        closing: string;
        closingNative: string | null;
        lines: Line[];
    } | null;
    filters: { from: string; to: string; corrections: boolean };
};

export default function Statement({
    entity,
    entities,
    accounts,
    account,
    report,
    filters,
}: Props) {
    const { t, locale } = useTrans();
    const query = {
        entity: entity.id,
        account: account?.id ?? null,
        from: filters.from,
        to: filters.to,
        corrections: filters.corrections ? 1 : null,
    };
    const go = (next: Record<string, string | number | null>) =>
        router.get(
            reports.statement().url,
            Object.fromEntries(
                Object.entries({ ...query, ...next }).filter(
                    ([, v]) => v !== null && v !== '',
                ),
            ),
            { preserveState: true },
        );
    const native = account?.currency && account.currency !== entity.currency;

    return (
        <>
            <Head title={t('Account statement')} />
            <div className="flex max-w-6xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Account statement')}
                    description={
                        account
                            ? account.label
                            : t('Choose an account to see its movements.')
                    }
                    actions={
                        account && (
                            <Button variant="outline" asChild>
                                <a
                                    href={
                                        reports.statement({
                                            query: {
                                                ...query,
                                                account: account.id,
                                                format: 'csv',
                                            } as Record<
                                                string,
                                                string | number
                                            >,
                                        }).url
                                    }
                                >
                                    <Download />
                                    CSV
                                </a>
                            </Button>
                        )
                    }
                />
                <div className="flex flex-wrap items-end gap-4">
                    <EntityPicker
                        entities={entities}
                        value={entity.id}
                        url={reports.statement().url}
                        query={{ from: filters.from, to: filters.to }}
                    />
                    <Combobox
                        aria-label={t('Account')}
                        className="w-72"
                        value={String(account?.id ?? '')}
                        onChange={(v) =>
                            go({
                                account: v ? Number(v) : null,
                            })
                        }
                        clearable
                        clearLabel={t('Choose an account')}
                        placeholder={t('Choose an account')}
                        options={accounts.map((a) => ({
                            value: String(a.id),
                            label: `${a.label} ${a.currency ? ` · ${a.currency}` : ''}`,
                        }))}
                    />
                    <div className="grid gap-1">
                        <Label htmlFor="st-from" className="text-xs">
                            {t('From')}
                        </Label>
                        <Input
                            id="st-from"
                            type="date"
                            className="h-9 w-40"
                            value={filters.from}
                            onChange={(e) =>
                                e.target.value && go({ from: e.target.value })
                            }
                        />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="st-to" className="text-xs">
                            {t('To')}
                        </Label>
                        <Input
                            id="st-to"
                            type="date"
                            className="h-9 w-40"
                            value={filters.to}
                            onChange={(e) =>
                                e.target.value && go({ to: e.target.value })
                            }
                        />
                    </div>
                    <label className="flex h-9 items-center gap-2 text-sm text-muted-foreground">
                        <Checkbox
                            checked={filters.corrections}
                            onCheckedChange={(v) =>
                                go({ corrections: v === true ? 1 : null })
                            }
                        />
                        {t('Show reversed entries')}
                    </label>
                </div>

                {report && (
                    <div className="surface">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>{t('Date')}</TableHead>
                                    <TableHead>{t('Description')}</TableHead>
                                    <TableHead className="text-right">
                                        {t('Debit')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Credit')}
                                    </TableHead>
                                    <TableHead className="text-right">
                                        {t('Balance, :currency', {
                                            currency: entity.currency,
                                        })}
                                    </TableHead>
                                    {native && (
                                        <TableHead className="text-right">
                                            {t('Balance, :currency', {
                                                currency: account.currency!,
                                            })}
                                        </TableHead>
                                    )}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                <TableRow className="bg-muted/40">
                                    <TableCell
                                        colSpan={4}
                                        className="font-medium"
                                    >
                                        {t('Opening balance')}
                                    </TableCell>
                                    <TableCell className="text-right font-medium tabular-nums">
                                        <Money value={report.opening} />
                                    </TableCell>
                                    {native && (
                                        <TableCell className="text-right font-medium tabular-nums">
                                            <Money
                                                value={report.openingNative}
                                            />
                                        </TableCell>
                                    )}
                                </TableRow>
                                {report.lines.map((l, i) => (
                                    <TableRow key={`${l.entryId}-${i}`}>
                                        <TableCell className="whitespace-nowrap tabular-nums">
                                            {formatDate(l.date, locale)}
                                        </TableCell>
                                        <TableCell>
                                            <Link
                                                href={transactions.show(
                                                    l.entryId,
                                                )}
                                                className="hover:underline"
                                            >
                                                {l.description ?? '—'}
                                            </Link>
                                            <div className="text-xs text-muted-foreground">
                                                <span className="font-mono">
                                                    {l.number}
                                                </span>
                                                {l.counterparty &&
                                                    ` · ${l.counterparty}`}
                                                {l.currency !==
                                                    entity.currency &&
                                                    ` · ${formatAmount(l.amount, l.currency, locale)}`}
                                            </div>
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {isZero(l.debit)
                                                ? ''
                                                : formatNumber(l.debit, locale)}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {isZero(l.credit)
                                                ? ''
                                                : formatNumber(
                                                      l.credit,
                                                      locale,
                                                  )}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            <Money value={l.balance} />
                                        </TableCell>
                                        {native && (
                                            <TableCell className="text-right tabular-nums">
                                                <Money
                                                    value={l.nativeBalance}
                                                />
                                            </TableCell>
                                        )}
                                    </TableRow>
                                ))}
                                <TableRow className="bg-muted/40">
                                    <TableCell
                                        colSpan={4}
                                        className="font-semibold"
                                    >
                                        {t('Closing balance')}
                                    </TableCell>
                                    <TableCell className="text-right font-semibold tabular-nums">
                                        <Money value={report.closing} />
                                    </TableCell>
                                    {native && (
                                        <TableCell className="text-right font-semibold tabular-nums">
                                            <Money
                                                value={report.closingNative}
                                            />
                                        </TableCell>
                                    )}
                                </TableRow>
                            </TableBody>
                        </Table>
                    </div>
                )}
            </div>
        </>
    );
}

Statement.layout = {
    breadcrumbs: [{ title: 'Account statement', href: reports.statement() }],
};
