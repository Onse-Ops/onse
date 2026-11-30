import { Head, Link, router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
import persons from '@/routes/persons';
import type { Paginated } from '@/types';

type PersonRow = {
    id: number;
    name: string;
    legalName: string;
    email: string | null;
    citizenship: string | null;
    hasLogin: boolean;
    activeRolesCount: number;
    activeShareholdingsCount: number;
    archived: boolean;
};

type Props = {
    persons: Paginated<PersonRow>;
    filters: { search: string; archived: boolean };
    currentEntity: { id: number; code: string } | null;
    canManage: boolean;
};

export default function PersonsIndex({
    persons: page,
    filters,
    currentEntity,
    canManage,
}: Props) {
    const { t, locale } = useTrans();
    const [search, setSearch] = useState(filters.search);

    const apply = (next: { archived?: boolean }) =>
        router.get(
            persons.index().url,
            {
                search: search || undefined,
                archived: (next.archived ?? filters.archived) ? 1 : undefined,
            },
            { preserveState: true, replace: true },
        );

    return (
        <>
            <Head title={t('Directory')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Directory')}
                    description={t(
                        'Shareholders, officers and — soon — employees and contractors.',
                    )}
                    actions={
                        canManage && (
                            <Button asChild>
                                <Link href={persons.create()}>
                                    <Plus />
                                    {t('Add person')}
                                </Link>
                            </Button>
                        )
                    }
                />

                {currentEntity && (
                    <Alert>
                        <AlertDescription>
                            {t(
                                'Showing people connected to :entity. Choose "All entities" in the header to see everyone.',
                                {
                                    entity: currentEntity.code,
                                },
                            )}
                        </AlertDescription>
                    </Alert>
                )}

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
                        placeholder={t('Search name or email')}
                        aria-label={t('Search name or email')}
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
                                <TableHead>{t('Citizenship')}</TableHead>
                                <TableHead>{t('Current roles')}</TableHead>
                                <TableHead>{t('Shareholdings')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {page.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={4}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No people found.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {page.data.map((p) => (
                                <TableRow key={p.id}>
                                    <TableCell>
                                        <Link
                                            href={persons.show(p.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {p.name}
                                        </Link>
                                        {p.hasLogin && (
                                            <Badge
                                                variant="outline"
                                                className="ml-2"
                                            >
                                                {t('Has login')}
                                            </Badge>
                                        )}
                                        {p.archived && (
                                            <Badge
                                                variant="outline"
                                                className="ml-2"
                                            >
                                                {t('Archived')}
                                            </Badge>
                                        )}
                                        {p.email && (
                                            <div className="text-xs text-muted-foreground">
                                                {p.email}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        {countryName(p.citizenship, locale)}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {p.activeRolesCount}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {p.activeShareholdingsCount}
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

PersonsIndex.layout = {
    breadcrumbs: [{ title: 'Directory', href: persons.index() }],
};
