import { Head, Link, router } from '@inertiajs/react';
import { Plus, Settings2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { InvoiceStatus } from '@/components/invoices/invoice-status';
import { Money } from '@/components/money';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import { formatDate } from '@/lib/intl';
import { isZero } from '@/lib/money';
import bills from '@/routes/finance/bills';
import invoices from '@/routes/finance/invoices';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    number: string | null;
    type: string;
    status: string;
    overdue: boolean;
    entity: string;
    partner: string;
    intercompany: boolean;
    reference: string | null;
    issueDate: string;
    dueDate: string | null;
    currency: string;
    total: string;
    due: string;
};

type Props = {
    kind: 'sales' | 'purchase';
    invoices: Paginated<Row>;
    summary: {
        currency: string;
        open: string;
        overdue: string;
        count: number;
    }[];
    filters: { status: string; search: string };
    canCreate: boolean;
};

const STATUSES = ['', 'open', 'overdue', 'draft', 'paid', 'cancelled'];

export default function InvoicesIndex({
    kind,
    invoices: page,
    summary,
    filters,
    canCreate,
}: Props) {
    const { t, locale } = useTrans();
    const [search, setSearch] = useState(filters.search);
    const sales = kind === 'sales';
    const go = (next: Record<string, string>) =>
        router.get(
            sales ? invoices.index().url : bills.index().url,
            Object.fromEntries(
                Object.entries({ ...filters, search, ...next }).filter(
                    ([, v]) => v !== '',
                ),
            ),
            { preserveState: true, preserveScroll: true, replace: true },
        );
    const statusLabels: Record<string, string> = {
        '': t('All'),
        open: t('Awaiting payment'),
        overdue: t('Overdue'),
        draft: t('Drafts'),
        paid: t('Paid'),
        cancelled: t('Cancelled'),
    };

    return (
        <>
            <Head title={sales ? t('Sales invoices') : t('Bills')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={sales ? t('Sales invoices') : t('Bills')}
                    description={
                        sales
                            ? t(
                                  'Invoices to customers and to our own companies. Issuing one books it; payments clear it.',
                              )
                            : t(
                                  'Bills from suppliers. Recording one books the cost and what we owe; payments clear it.',
                              )
                    }
                    actions={
                        <div className="flex gap-2">
                            <Button variant="outline" asChild>
                                <Link href={invoices.settings()}>
                                    <Settings2 />
                                    {t('Settings')}
                                </Link>
                            </Button>
                            {canCreate && (
                                <Button asChild>
                                    <Link
                                        href={invoices.create({
                                            query: { kind },
                                        })}
                                    >
                                        <Plus />
                                        {sales
                                            ? t('New invoice')
                                            : t('New bill')}
                                    </Link>
                                </Button>
                            )}
                        </div>
                    }
                />

                {summary.length > 0 && (
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        {summary.map((s) => (
                            <div
                                key={s.currency}
                                className="flex flex-col gap-1 surface p-4"
                            >
                                <span className="text-sm text-muted-foreground">
                                    {sales ? t('To receive') : t('To pay')} ·{' '}
                                    {s.currency}
                                </span>
                                <span className="text-2xl font-medium tracking-tight">
                                    <Money
                                        value={s.open}
                                        currency={s.currency}
                                        tone="none"
                                    />
                                </span>
                                <span
                                    className={`text-xs ${isZero(s.overdue) ? 'text-muted-foreground' : 'text-negative'}`}
                                >
                                    {isZero(s.overdue)
                                        ? t(':n open, none overdue', {
                                              n: s.count,
                                          })
                                        : t(':amount overdue', {
                                              amount: s.overdue,
                                          })}
                                </span>
                            </div>
                        ))}
                    </div>
                )}

                <div className="flex flex-wrap items-center gap-2">
                    <div className="flex flex-wrap gap-1">
                        {STATUSES.map((s) => (
                            <Button
                                key={s}
                                size="sm"
                                variant={
                                    filters.status === s ? 'secondary' : 'ghost'
                                }
                                onClick={() => go({ status: s })}
                            >
                                {statusLabels[s]}
                            </Button>
                        ))}
                    </div>
                    <form
                        className="ms-auto w-full sm:w-64"
                        onSubmit={(e: FormEvent) => {
                            e.preventDefault();
                            go({});
                        }}
                    >
                        <Input
                            type="search"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder={t('Number, reference or name…')}
                            aria-label={t('Search')}
                        />
                    </form>
                </div>

                <div className="surface overflow-x-auto">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Number')}</TableHead>
                                <TableHead>
                                    {sales ? t('Customer') : t('Supplier')}
                                </TableHead>
                                <TableHead>{t('Entity')}</TableHead>
                                <TableHead>{t('Date')}</TableHead>
                                <TableHead>{t('Due')}</TableHead>
                                <TableHead className="text-right">
                                    {t('Total')}
                                </TableHead>
                                <TableHead className="text-right">
                                    {t('Still due')}
                                </TableHead>
                                <TableHead>{t('Status')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {page.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={8}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {sales
                                            ? t('No invoices yet.')
                                            : t('No bills yet.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {page.data.map((i) => (
                                <TableRow key={i.id}>
                                    <TableCell className="whitespace-nowrap">
                                        <Link
                                            href={invoices.show(i.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {i.number ?? t('Draft')}
                                        </Link>
                                        {i.reference && (
                                            <div className="text-xs text-muted-foreground">
                                                {i.reference}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        {i.partner}
                                        {i.intercompany && (
                                            <Badge
                                                variant="outline"
                                                className="ms-2"
                                            >
                                                {t('Group')}
                                            </Badge>
                                        )}
                                    </TableCell>
                                    <TableCell className="font-mono">
                                        {i.entity}
                                    </TableCell>
                                    <TableCell className="whitespace-nowrap">
                                        {formatDate(i.issueDate, locale)}
                                    </TableCell>
                                    <TableCell className="whitespace-nowrap">
                                        {i.dueDate
                                            ? formatDate(i.dueDate, locale)
                                            : '—'}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Money
                                            value={i.total}
                                            currency={i.currency}
                                            tone="none"
                                        />
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Money
                                            value={i.due}
                                            currency={i.currency}
                                            tone="none"
                                        />
                                    </TableCell>
                                    <TableCell>
                                        <InvoiceStatus
                                            status={i.status}
                                            overdue={i.overdue}
                                            type={i.type}
                                            partlyPaid={
                                                i.status === 'issued' &&
                                                i.due !== i.total
                                            }
                                        />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
                <Pagination page={page} />
            </div>
        </>
    );
}

InvoicesIndex.layout = {
    breadcrumbs: [{ title: 'Invoices', href: invoices.index() }],
};
