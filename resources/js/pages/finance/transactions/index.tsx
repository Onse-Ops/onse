import { Head, Link, router } from '@inertiajs/react';
import { Money } from '@/components/money';
import {
    ArrowLeftRight,
    ChevronDown,
    FileText,
    Landmark,
    Minus,
    Plus,
} from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { FilterBar } from '@/components/filter-bar';
import { DateRangeChip, FilterChips } from '@/components/filters';
import { StatusBadge } from '@/components/finance/status-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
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
import postingRules from '@/routes/finance/rules';
import transactions from '@/routes/finance/transactions';
import type { Paginated } from '@/types';
import { Combobox } from '@/components/ui/combobox';

type Row = {
    id: number;
    number: string | null;
    date: string;
    description: string;
    type: string;
    typeLabel: string;
    status: string;
    entity: string;
    total: string;
    currency: string;
    original: { amount: string; currency: string } | null;
    isIntercompany: boolean;
    isReversed: boolean;
    isReversal: boolean;
};

type Filters = {
    entity: number | null;
    status: string | null;
    type: string | null;
    from: string | null;
    to: string | null;
    search: string;
    account: number | null;
    corrections: boolean;
};

type Props = {
    entries: Paginated<Row>;
    filters: Filters;
    entities: { id: number; code: string; name: string }[];
    types: { value: string; label: string }[];
    /** Posting rules the viewer can record by. */
    rules: { id: number; name: string; entity: string }[];
    canPost: boolean;
    canManual: boolean;
};

export default function TransactionsIndex({
    entries,
    filters,
    entities,
    types,
    rules,
    canPost,
    canManual,
}: Props) {
    const { t, locale } = useTrans();
    const [search, setSearch] = useState(filters.search);

    const apply = (next: Partial<Filters>) =>
        router.get(
            transactions.index().url,
            cleanup({ ...filters, search, ...next }),
            { preserveState: true, replace: true },
        );

    return (
        <>
            <Head title={t('Transactions')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Transactions')}
                    description={t(
                        'Every financial event, kept as balanced double-entry journal entries.',
                    )}
                    actions={
                        canPost && (
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button>
                                        <Plus />
                                        {t('New')}
                                        <ChevronDown />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                    <DropdownMenuItem asChild>
                                        <Link
                                            href={transactions.create(
                                                'expense',
                                            )}
                                        >
                                            <Minus />
                                            {t('Expense')}
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem asChild>
                                        <Link
                                            href={transactions.create('income')}
                                        >
                                            <Plus />
                                            {t('Income')}
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem asChild>
                                        <Link
                                            href={transactions.create(
                                                'transfer',
                                            )}
                                        >
                                            <ArrowLeftRight />
                                            {t('Transfer')}
                                        </Link>
                                    </DropdownMenuItem>
                                    <DropdownMenuItem asChild>
                                        <Link
                                            href={transactions.create(
                                                'intercompany',
                                            )}
                                        >
                                            <Landmark />
                                            {t('Intercompany transfer')}
                                        </Link>
                                    </DropdownMenuItem>
                                    {canManual && (
                                        <DropdownMenuItem asChild>
                                            <Link
                                                href={transactions.create(
                                                    'manual',
                                                )}
                                            >
                                                <FileText />
                                                {t('Manual journal')}
                                            </Link>
                                        </DropdownMenuItem>
                                    )}
                                    {rules.length > 0 && (
                                        <>
                                            <DropdownMenuSeparator />
                                            <DropdownMenuLabel>
                                                {t('By posting rule')}
                                            </DropdownMenuLabel>
                                            {rules.map((r) => (
                                                <DropdownMenuItem
                                                    key={r.id}
                                                    asChild
                                                >
                                                    <Link
                                                        href={postingRules.entries.create(
                                                            r.id,
                                                        )}
                                                    >
                                                        {r.name}
                                                        <span className="ms-auto ps-3 text-xs text-muted-foreground">
                                                            {r.entity}
                                                        </span>
                                                    </Link>
                                                </DropdownMenuItem>
                                            ))}
                                        </>
                                    )}
                                </DropdownMenuContent>
                            </DropdownMenu>
                        )
                    }
                />

                <FilterChips
                    label={t('Status')}
                    value={filters.status ?? ''}
                    onChange={(v) => apply({ status: v || null })}
                    options={[
                        { value: '', label: t('All') },
                        { value: 'posted', label: t('Posted') },
                        { value: 'draft', label: t('Draft') },
                    ]}
                />

                <form
                    className="flex flex-wrap items-center gap-2"
                    onSubmit={(e) => {
                        e.preventDefault();
                        apply({});
                    }}
                >
                    <Input
                        type="search"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('Search description or number')}
                        aria-label={t('Search description or number')}
                        className="max-w-xs max-sm:w-auto max-sm:min-w-0 max-sm:flex-1 max-sm:basis-36"
                    />
                    <FilterBar
                        count={
                            [
                                filters.entity,
                                filters.type,
                                filters.from ?? filters.to,
                                filters.corrections,
                            ].filter(Boolean).length
                        }
                    >
                        <Combobox
                            aria-label={t('Entity')}
                            className="w-40"
                            value={String(filters.entity ?? '')}
                            onChange={(v) =>
                                apply({
                                    entity: v ? Number(v) : null,
                                })
                            }
                            clearable
                            clearLabel={t('All entities')}
                            placeholder={t('All entities')}
                            options={entities.map((e) => ({
                                value: String(e.id),
                                label: e.code,
                            }))}
                        />
                        <NativeSelect
                            aria-label={t('Type')}
                            className="w-48"
                            value={filters.type ?? ''}
                            onChange={(e) =>
                                apply({ type: e.target.value || null })
                            }
                        >
                            <option value="">{t('All types')}</option>
                            {types.map((ty) => (
                                <option key={ty.value} value={ty.value}>
                                    {ty.label}
                                </option>
                            ))}
                        </NativeSelect>
                        <DateRangeChip
                            from={filters.from}
                            to={filters.to}
                            onChange={(r) => apply(r)}
                        />
                        <label className="flex items-center gap-2 text-sm text-muted-foreground">
                            <Checkbox
                                checked={filters.corrections}
                                onCheckedChange={(v) =>
                                    apply({ corrections: v === true })
                                }
                            />
                            {t('Show reversed entries')}
                        </label>
                    </FilterBar>
                </form>

                <div className="surface">
                    <Table phone="lines">
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Date')}</TableHead>
                                <TableHead>{t('Number')}</TableHead>
                                <TableHead>{t('Description')}</TableHead>
                                <TableHead>{t('Entity')}</TableHead>
                                <TableHead className="text-right">
                                    {t('Amount')}
                                </TableHead>
                                <TableHead>{t('Status')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {entries.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={6}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t(
                                            'No transactions match these filters.',
                                        )}
                                    </TableCell>
                                </TableRow>
                            )}
                            {entries.data.map((e) => (
                                <TableRow
                                    key={e.id}
                                    className={
                                        e.isReversed || e.isReversal
                                            ? 'text-muted-foreground'
                                            : undefined
                                    }
                                >
                                    <TableCell
                                        phone="detail"
                                        className="whitespace-nowrap tabular-nums"
                                    >
                                        {formatDate(e.date, locale)}
                                        <span className="hidden phone:inline">
                                            {' · '}
                                            {e.typeLabel}
                                        </span>
                                    </TableCell>
                                    <TableCell
                                        phone="hidden"
                                        className="font-mono text-xs whitespace-nowrap"
                                    >
                                        {e.number ?? '—'}
                                    </TableCell>
                                    <TableCell phone="title">
                                        <Link
                                            data-row-link
                                            href={transactions.show(e.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {e.description}
                                        </Link>
                                        <div className="text-xs text-muted-foreground phone:hidden">
                                            {e.typeLabel}
                                        </div>
                                    </TableCell>
                                    <TableCell
                                        phone="detail"
                                        className="font-mono"
                                    >
                                        {e.entity}
                                    </TableCell>
                                    <TableCell
                                        phone="amount"
                                        className="text-right whitespace-nowrap tabular-nums"
                                    >
                                        {e.original ? (
                                            <>
                                                <Money
                                                    value={e.original.amount}
                                                    currency={
                                                        e.original.currency
                                                    }
                                                />
                                                <div className="text-xs text-muted-foreground">
                                                    <Money
                                                        value={e.total}
                                                        currency={e.currency}
                                                        tone="none"
                                                    />
                                                </div>
                                            </>
                                        ) : (
                                            <Money
                                                value={e.total}
                                                currency={e.currency}
                                            />
                                        )}
                                    </TableCell>
                                    <TableCell
                                        // Most are posted: a phone names the others.
                                        phone={
                                            e.status === 'posted' &&
                                            !e.isReversed &&
                                            !e.isReversal
                                                ? 'hidden'
                                                : 'status'
                                        }
                                    >
                                        {e.isReversed ? (
                                            <Badge variant="muted">
                                                {t('Reversed')}
                                            </Badge>
                                        ) : e.isReversal ? (
                                            <Badge variant="muted">
                                                {t('Reversal')}
                                            </Badge>
                                        ) : (
                                            <StatusBadge status={e.status} />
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

function cleanup(
    filters: Record<string, string | number | boolean | null | undefined>,
): Record<string, string | number> {
    // Flags go in the URL only when on (?corrections=1).
    return Object.fromEntries(
        Object.entries(filters)
            .filter(
                ([, v]) =>
                    v !== null && v !== '' && v !== undefined && v !== false,
            )
            .map(([k, v]) => [k, v === true ? 1 : (v as string | number)]),
    );
}

TransactionsIndex.layout = {
    breadcrumbs: [{ title: 'Transactions', href: transactions.index() }],
};
