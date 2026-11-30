import { Head, Link, router } from '@inertiajs/react';
import { FileText } from 'lucide-react';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import agreements from '@/routes/people/agreements';
import templates from '@/routes/people/templates';
import persons from '@/routes/persons';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    title: string;
    type: string;
    person: { id: number; name: string };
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
                    {t('Create an agreement from a person’s page.')}
                </p>
                <NativeSelect
                    aria-label={t('Status')}
                    className="w-52"
                    value={filters.status ?? ''}
                    onChange={(e) =>
                        router.get(
                            agreements.index().url,
                            e.target.value ? { status: e.target.value } : {},
                            { preserveState: true, replace: true },
                        )
                    }
                >
                    <option value="">{t('All statuses')}</option>
                    {statuses.map((s) => (
                        <option key={s.value} value={s.value}>
                            {s.label}
                        </option>
                    ))}
                </NativeSelect>
                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Agreement')}</TableHead>
                                <TableHead>{t('Person')}</TableHead>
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
                                        <Link
                                            href={persons.show(a.person.id)}
                                            className="hover:underline"
                                        >
                                            {a.person.name}
                                        </Link>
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
