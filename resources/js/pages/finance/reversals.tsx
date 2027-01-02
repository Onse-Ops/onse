import { Head, Link, router } from '@inertiajs/react';
import { RotateCcw } from 'lucide-react';
import { useState } from 'react';
import { FilterBar } from '@/components/filter-bar';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { Money } from '@/components/money';
import { Badge } from '@/components/ui/badge';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { useTrans } from '@/hooks/use-trans';
import { formatDateTime } from '@/lib/format';
import { formatDate } from '@/lib/intl';
import reversals from '@/routes/finance/reversals';
import transactions from '@/routes/finance/transactions';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    number: string | null;
    date: string;
    entity: string;
    currency: string;
    total: string;
    reason: string | null;
    reversedBy: string | null;
    reversedAt: string | null;
    via: 'web' | 'api' | 'mcp' | 'system' | 'payroll' | null;
    isIntercompany: boolean;
    original: {
        id: number;
        number: string | null;
        date: string;
        description: string;
        typeLabel: string;
        createdBy: string | null;
        original: { amount: string; currency: string } | null;
    } | null;
};

type Filters = {
    entity: number | null;
    from: string | null;
    to: string | null;
    search: string;
};

type Props = {
    entries: Paginated<Row>;
    filters: Filters;
    entities: { id: number; code: string }[];
};

export default function Reversals({ entries, filters, entities }: Props) {
    const { t, locale } = useTrans();
    const [search, setSearch] = useState(filters.search);

    const apply = (next: Partial<Filters>) =>
        router.get(
            reversals.index().url,
            Object.fromEntries(
                Object.entries({ ...filters, search, ...next }).filter(
                    ([, v]) => v !== null && v !== '',
                ),
            ),
            { preserveState: true, replace: true },
        );

    const viaLabel: Record<string, string> = {
        mcp: t('AI assistant'),
        api: t('Integration'),
        payroll: t('Payroll'),
        system: t('System'),
    };

    return (
        <>
            <Head title={t('Reversals')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Reversals')}
                    description={t(
                        'Entries that were cancelled, with who did it, when and why. Each pair nets to zero, so the transaction list hides them.',
                    )}
                />

                <form
                    className="flex flex-wrap gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        apply({});
                    }}
                >
                    <Input
                        type="search"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('Search reason, description or number')}
                        aria-label={t('Search reason, description or number')}
                        className="max-w-xs max-sm:w-auto max-sm:min-w-0 max-sm:flex-1 max-sm:basis-36"
                    />
                    <FilterBar
                        count={
                            [filters.entity, filters.from, filters.to].filter(
                                Boolean,
                            ).length
                        }
                    >
                        <Combobox
                            aria-label={t('Entity')}
                            className="w-40"
                            value={String(filters.entity ?? '')}
                            onChange={(v) =>
                                apply({ entity: v ? Number(v) : null })
                            }
                            clearable
                            clearLabel={t('All entities')}
                            placeholder={t('All entities')}
                            options={entities.map((e) => ({
                                value: String(e.id),
                                label: e.code,
                            }))}
                        />
                        <Input
                            type="date"
                            aria-label={t('From')}
                            className="w-40"
                            value={filters.from ?? ''}
                            onChange={(e) =>
                                apply({ from: e.target.value || null })
                            }
                        />
                        <Input
                            type="date"
                            aria-label={t('To')}
                            className="w-40"
                            value={filters.to ?? ''}
                            onChange={(e) =>
                                apply({ to: e.target.value || null })
                            }
                        />
                    </FilterBar>
                </form>

                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Reversed entry')}</TableHead>
                                <TableHead className="text-right">
                                    {t('Amount')}
                                </TableHead>
                                <TableHead>{t('Reason')}</TableHead>
                                <TableHead>{t('Reversed by')}</TableHead>
                                <TableHead>{t('Reversal')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {entries.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No reversals match these filters.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {entries.data.map((r) => (
                                <TableRow key={r.id} className="align-top">
                                    <TableCell>
                                        {r.original ? (
                                            <>
                                                <Link
                                                    href={transactions.show(
                                                        r.original.id,
                                                    )}
                                                    className="font-medium hover:underline"
                                                >
                                                    {r.original.description}
                                                </Link>
                                                <div className="text-xs text-muted-foreground">
                                                    <span className="font-mono">
                                                        {r.original.number}
                                                    </span>
                                                    {' · '}
                                                    {formatDate(
                                                        r.original.date,
                                                        locale,
                                                    )}
                                                    {' · '}
                                                    {r.original.typeLabel}
                                                    {' · '}
                                                    <span className="font-mono">
                                                        {r.entity}
                                                    </span>
                                                    {r.original.createdBy &&
                                                        ` · ${t('booked by :name', { name: r.original.createdBy })}`}
                                                </div>
                                            </>
                                        ) : (
                                            '—'
                                        )}
                                    </TableCell>
                                    <TableCell className="text-right whitespace-nowrap tabular-nums">
                                        {r.original?.original ? (
                                            <>
                                                <Money
                                                    value={
                                                        r.original.original
                                                            .amount
                                                    }
                                                    currency={
                                                        r.original.original
                                                            .currency
                                                    }
                                                    tone="none"
                                                />
                                                <div className="text-xs text-muted-foreground">
                                                    <Money
                                                        value={r.total}
                                                        currency={r.currency}
                                                        tone="none"
                                                    />
                                                </div>
                                            </>
                                        ) : (
                                            <Money
                                                value={r.total}
                                                currency={r.currency}
                                                tone="none"
                                            />
                                        )}
                                    </TableCell>
                                    <TableCell className="max-w-sm">
                                        {r.reason ?? (
                                            <span className="text-muted-foreground">
                                                {t('No reason given')}
                                            </span>
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        <div>{r.reversedBy ?? '—'}</div>
                                        <div className="flex flex-wrap items-center gap-1 text-xs text-muted-foreground">
                                            {r.reversedAt &&
                                                formatDateTime(
                                                    r.reversedAt,
                                                    locale,
                                                )}
                                            {r.via && viaLabel[r.via] && (
                                                <Badge variant="muted">
                                                    {viaLabel[r.via]}
                                                </Badge>
                                            )}
                                        </div>
                                    </TableCell>
                                    <TableCell className="whitespace-nowrap">
                                        <Link
                                            href={transactions.show(r.id)}
                                            className="inline-flex items-center gap-1 font-mono text-xs hover:underline"
                                        >
                                            <RotateCcw className="size-3" />
                                            {r.number}
                                        </Link>
                                        <div className="text-xs text-muted-foreground">
                                            {t('dated :date', {
                                                date: formatDate(
                                                    r.date,
                                                    locale,
                                                ),
                                            })}
                                        </div>
                                        {r.isIntercompany && (
                                            <Badge variant="muted">
                                                {t('Intercompany')}
                                            </Badge>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>

                <Pagination page={entries} />
            </div>
        </>
    );
}

Reversals.layout = {
    breadcrumbs: [
        { title: 'Transactions', href: transactions.index() },
        { title: 'Reversals', href: reversals.index() },
    ],
};
