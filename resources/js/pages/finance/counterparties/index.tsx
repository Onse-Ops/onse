import { Head, Link, router } from '@inertiajs/react';
import { action } from '@/lib/action';
import { Archive, ArchiveRestore, Pencil, Plus } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { CounterpartyDialog } from '@/components/finance/counterparty-dialog';
import { Pagination } from '@/components/admin/pagination';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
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
import { countryName } from '@/lib/intl';
import counterparties from '@/routes/finance/counterparties';
import type { Paginated } from '@/types';

type Row = {
    id: number;
    name: string;
    kind: string;
    kindLabel: string;
    taxId: string | null;
    address: string | null;
    country: string | null;
    email: string | null;
    website: string | null;
    login: string | null;
    notes: string | null;
    archived: boolean;
    /** null without finance access. */
    linesCount: number | null;
};

type Props = {
    counterparties: Paginated<Row>;
    filters: { search: string; archived: boolean };
    kinds: { value: string; label: string }[];
    countries: string[];
    canManage: boolean;
};

export default function Counterparties({
    counterparties: page,
    filters,
    kinds,
    countries,
    canManage,
}: Props) {
    const { t, locale } = useTrans();
    const [search, setSearch] = useState(filters.search);
    const apply = (next: { archived?: boolean }) =>
        router.get(
            counterparties.index().url,
            {
                search: search || undefined,
                archived: (next.archived ?? filters.archived) ? 1 : undefined,
            },
            { preserveState: true, replace: true },
        );

    return (
        <>
            <Head title={t('Counterparties')} />
            <div className="flex max-w-5xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Counterparties')}
                    description={t(
                        'Vendors and customers, shared by all entities.',
                    )}
                    actions={
                        canManage && (
                            <CounterpartyDialog
                                kinds={kinds}
                                countries={countries}
                                trigger={
                                    <Button>
                                        <Plus />
                                        {t('Add counterparty')}
                                    </Button>
                                }
                            />
                        )
                    }
                />
                <form
                    className="flex flex-wrap items-center gap-4"
                    onSubmit={(e) => {
                        e.preventDefault();
                        apply({});
                    }}
                >
                    <Input
                        type="search"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder={t('Search')}
                        aria-label={t('Search')}
                        className="max-w-xs"
                    />
                    <label className="flex items-center gap-2 text-sm">
                        <Checkbox
                            checked={filters.archived}
                            onCheckedChange={(v) =>
                                apply({ archived: v === true })
                            }
                        />
                        {t('Archived only')}
                    </label>
                </form>
                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Name')}</TableHead>
                                <TableHead>{t('Kind')}</TableHead>
                                <TableHead>{t('Country')}</TableHead>
                                <TableHead>{t('Tax ID')}</TableHead>
                                <TableHead className="text-right">
                                    {t('Postings')}
                                </TableHead>
                                <TableHead className="w-24" />
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {page.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={6}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No counterparties yet.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {page.data.map((c) => (
                                <TableRow key={c.id}>
                                    <TableCell>
                                        <Link
                                            href={counterparties.show(c.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {c.name}
                                        </Link>
                                        {(c.email || c.website || c.login) && (
                                            <div className="flex flex-wrap gap-x-2 text-xs text-muted-foreground">
                                                {c.website && (
                                                    <a
                                                        href={c.website}
                                                        target="_blank"
                                                        rel="noreferrer noopener"
                                                        className="hover:underline"
                                                    >
                                                        {c.website.replace(
                                                            /^https?:\/\//,
                                                            '',
                                                        )}
                                                    </a>
                                                )}
                                                {c.login && (
                                                    <span>
                                                        {t('Login')}: {c.login}
                                                    </span>
                                                )}
                                                {c.email && (
                                                    <span>{c.email}</span>
                                                )}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        <Badge variant="outline">
                                            {c.kindLabel}
                                        </Badge>
                                    </TableCell>
                                    <TableCell>
                                        {countryName(c.country, locale)}
                                    </TableCell>
                                    <TableCell className="font-mono text-xs">
                                        {c.taxId ?? '—'}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {c.linesCount ?? '—'}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        {canManage && (
                                            <>
                                                <CounterpartyDialog
                                                    kinds={kinds}
                                                    countries={countries}
                                                    counterparty={c}
                                                    trigger={
                                                        <Button
                                                            variant="ghost"
                                                            size="icon"
                                                            aria-label={t(
                                                                'Edit',
                                                            )}
                                                        >
                                                            <Pencil />
                                                        </Button>
                                                    }
                                                />
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    aria-label={
                                                        c.archived
                                                            ? t('Restore')
                                                            : t('Archive')
                                                    }
                                                    onClick={() =>
                                                        action.post(
                                                            counterparties.archive.url(
                                                                c.id,
                                                            ),
                                                            {},
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    {c.archived ? (
                                                        <ArchiveRestore />
                                                    ) : (
                                                        <Archive />
                                                    )}
                                                </Button>
                                            </>
                                        )}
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

Counterparties.layout = {
    breadcrumbs: [{ title: 'Counterparties', href: counterparties.index() }],
};
