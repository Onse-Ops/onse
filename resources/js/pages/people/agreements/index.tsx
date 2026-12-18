import { Head, Link, router } from '@inertiajs/react';
import { FileText } from 'lucide-react';
import { FilterChips } from '@/components/filters';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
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
import { formatDate } from '@/lib/intl';
import counterparties from '@/routes/finance/counterparties';
import agreements from '@/routes/people/agreements';
import templates from '@/routes/people/templates';
import persons from '@/routes/persons';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    title: string;
    type: string;
    person: { id: number; name: string } | null;
    counterparty: { id: number; name: string } | null;
    entity: string;
    status: string;
    statusLabel: string;
    signed: number;
    signers: number;
    expiryDate: string | null;
};

type Props = {
    agreements: Paginated<Row>;
    filters: { status: string | null };
    statuses: { value: string; label: string }[];
    canManageTemplates: boolean;
};

export default function AgreementsIndex({
    agreements: page,
    filters,
    statuses,
    canManageTemplates,
}: Props) {
    const { t, locale } = useTrans();

    return (
        <>
            <Head title={t('Agreements')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Agreements')}
                    description={t(
                        'Contracts, NDAs and policies — signed in the app with a simple electronic signature.',
                    )}
                    actions={
                        canManageTemplates && (
                            <Button variant="outline" asChild>
                                <Link href={templates.index()}>
                                    <FileText />
                                    {t('Templates')}
                                </Link>
                            </Button>
                        )
                    }
                />
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Create an agreement from a person’s or a counterparty’s page.',
                    )}
                </p>
                <FilterChips
                    label={t('Status')}
                    value={filters.status ?? ''}
                    onChange={(v) =>
                        router.get(
                            agreements.index().url,
                            v ? { status: v } : {},
                            { preserveState: true, replace: true },
                        )
                    }
                    options={[{ value: '', label: t('All') }, ...statuses]}
                />
                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Agreement')}</TableHead>
                                <TableHead>{t('Party')}</TableHead>
                                <TableHead>{t('Signatures')}</TableHead>
                                <TableHead>{t('Status')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {page.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={4}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No agreements.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {page.data.map((a) => (
                                <TableRow key={a.id}>
                                    <TableCell>
                                        <Link
                                            href={agreements.show(a.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {a.title}
                                        </Link>
                                        <div className="text-xs text-muted-foreground">
                                            {a.type} · {a.entity}
                                            {a.expiryDate &&
                                                ` · ${t('until :date', { date: formatDate(a.expiryDate, locale) })}`}
                                        </div>
                                    </TableCell>
                                    <TableCell>
                                        {a.person ? (
                                            <Link
                                                href={persons.show(a.person.id)}
                                                className="hover:underline"
                                            >
                                                {a.person.name}
                                            </Link>
                                        ) : (
                                            a.counterparty && (
                                                <Link
                                                    href={counterparties.show(
                                                        a.counterparty.id,
                                                    )}
                                                    className="hover:underline"
                                                >
                                                    {a.counterparty.name}
                                                </Link>
                                            )
                                        )}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {a.signed}/{a.signers}
                                    </TableCell>
                                    <TableCell>
                                        <Badge
                                            variant={
                                                a.status === 'signed'
                                                    ? 'secondary'
                                                    : 'outline'
                                            }
                                        >
                                            {a.statusLabel}
                                        </Badge>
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

AgreementsIndex.layout = {
    breadcrumbs: [{ title: 'Agreements', href: agreements.index() }],
};
