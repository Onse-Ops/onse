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
import { StatusBadge } from '@/components/finance/status-badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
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
};

type Filters = {
    entity: number | null;
    status: string | null;
    type: string | null;
    from: string | null;
    to: string | null;
    search: string;
    account: number | null;
};

type Props = {
    entries: Paginated<Row>;
    filters: Filters;
    entities: { id: number; code: string; name: string }[];
    types: { value: string; label: string }[];
    canPost: boolean;
    canManual: boolean;
};

export default function TransactionsIndex({
    entries,
    filters,
    entities,
    types,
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
                                </DropdownMenuContent>
                            </DropdownMenu>
                        )
                    }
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
                        placeholder={t('Search description or number')}
                        aria-label={t('Search description or number')}
                        className="max-w-xs"
                    />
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
                    <NativeSelect
                        aria-label={t('Status')}
                        className="w-36"
                        value={filters.status ?? ''}
                        onChange={(e) =>
                            apply({ status: e.target.value || null })
                        }
                    >
                        <option value="">{t('All statuses')}</option>
                        <option value="posted">{t('Posted')}</option>
                        <option value="draft">{t('Draft')}</option>
                    </NativeSelect>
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
                        onChange={(e) => apply({ to: e.target.value || null })}
                    />
                </form>

                <div className="surface">
                    <Table>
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
                                <TableRow key={e.id}>
                                    <TableCell className="whitespace-nowrap tabular-nums">
                                        {formatDate(e.date, locale)}
                                    </TableCell>
                                    <TableCell className="font-mono text-xs whitespace-nowrap">
                                        {e.number ?? '—'}
                                    </TableCell>
                                    <TableCell>
                                        <Link
                                            href={transactions.show(e.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {e.description}
                                        </Link>
                                        <div className="text-xs text-muted-foreground">
                                            {e.typeLabel}
                                        </div>
                                    </TableCell>
                                    <TableCell className="font-mono">
                                        {e.entity}
                                    </TableCell>
                                    <TableCell className="text-right whitespace-nowrap tabular-nums">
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
                                    <TableCell>
                                        <StatusBadge status={e.status} />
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
    filters: Record<string, string | number | null | undefined>,
): Record<string, string | number> {
    return Object.fromEntries(
        Object.entries(filters).filter(
            (e): e is [string, string | number] =>
                e[1] !== null && e[1] !== '' && e[1] !== undefined,
        ),
    );
}

TransactionsIndex.layout = {
    breadcrumbs: [{ title: 'Transactions', href: transactions.index() }],
};
