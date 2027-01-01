import { Head, Link, router } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { FilterChips } from '@/components/filters';
import { PageHeader } from '@/components/admin/page-header';
import { GroupBadge } from '@/components/group-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import { useModules } from '@/hooks/use-modules';
import { useTrans } from '@/hooks/use-trans';
import { countryName } from '@/lib/intl';
import { cn } from '@/lib/utils';
import entities from '@/routes/holding/entities';

type Group = { id: number; name: string; color: string };

type EntityRow = {
    id: number;
    code: string;
    name: string;
    legalName: string | null;
    country: string | null;
    currency: string;
    status: string;
    statusLabel: string;
    groups: Group[];
    officersCount: number;
    subsidiariesCount: number;
};

type Filters = { search: string; status: string | null; group: number | null };

type Props = {
    entities: EntityRow[];
    groups: Group[];
    statuses: { value: string; label: string }[];
    filters: Filters;
    canCreate: boolean;
    currentEntityId: number | null;
};

export default function EntitiesIndex({
    entities: rows,
    groups,
    statuses,
    filters,
    canCreate,
    currentEntityId,
}: Props) {
    const { t, locale } = useTrans();
    const structure = useModules()('structure');
    const [search, setSearch] = useState(filters.search);

    const apply = (next: Partial<Filters>) =>
        router.get(
            entities.index().url,
            { ...filters, search, ...next },
            { preserveState: true, replace: true },
        );

    return (
        <>
            <Head title={t('Entities')} />
            <div className="flex flex-col gap-6 p-4">
                <PageHeader
                    title={t('Entities')}
                    description={t('Legal entities of the holding.')}
                    actions={
                        canCreate && (
                            <Button asChild>
                                <Link href={entities.create()}>
                                    <Plus />
                                    {t('Add entity')}
                                </Link>
                            </Button>
                        )
                    }
                />

                <FilterChips
                    label={t('Status')}
                    value={filters.status ?? ''}
                    onChange={(v) => apply({ status: v || null })}
                    options={[{ value: '', label: t('All') }, ...statuses]}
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
                        placeholder={t('Search code or name')}
                        aria-label={t('Search code or name')}
                        className="max-w-xs"
                    />
                    {groups.length > 0 && (
                        <NativeSelect
                            aria-label={t('Group')}
                            className="w-44"
                            value={filters.group ?? ''}
                            onChange={(e) =>
                                apply({
                                    group: e.target.value
                                        ? Number(e.target.value)
                                        : null,
                                })
                            }
                        >
                            <option value="">{t('All groups')}</option>
                            {groups.map((g) => (
                                <option key={g.id} value={g.id}>
                                    {g.name}
                                </option>
                            ))}
                        </NativeSelect>
                    )}
                </form>

                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Code')}</TableHead>
                                <TableHead>{t('Name')}</TableHead>
                                <TableHead>{t('Country')}</TableHead>
                                <TableHead>{t('Currency')}</TableHead>
                                {structure && (
                                    <TableHead>{t('Groups')}</TableHead>
                                )}
                                <TableHead>{t('Status')}</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={structure ? 6 : 5}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {t('No entities yet.')}
                                    </TableCell>
                                </TableRow>
                            )}
                            {rows.map((e) => (
                                <TableRow
                                    key={e.id}
                                    className={cn(
                                        e.id === currentEntityId &&
                                            'bg-muted/50',
                                    )}
                                >
                                    <TableCell className="font-mono">
                                        <Link
                                            href={entities.show(e.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {e.code}
                                        </Link>
                                    </TableCell>
                                    <TableCell>
                                        {e.name}
                                        {e.legalName && (
                                            <div className="text-xs text-muted-foreground">
                                                {e.legalName}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        {countryName(e.country, locale)}
                                    </TableCell>
                                    <TableCell className="font-mono">
                                        {e.currency}
                                    </TableCell>
                                    {structure && (
                                        <TableCell>
                                            <div className="flex flex-wrap gap-1">
                                                {e.groups.map((g) => (
                                                    <GroupBadge
                                                        key={g.id}
                                                        {...g}
                                                    />
                                                ))}
                                            </div>
                                        </TableCell>
                                    )}
                                    <TableCell>
                                        <Badge
                                            variant={
                                                e.status === 'active'
                                                    ? 'secondary'
                                                    : 'outline'
                                            }
                                        >
                                            {e.statusLabel}
                                        </Badge>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </div>
        </>
    );
}

EntitiesIndex.layout = {
    breadcrumbs: [{ title: 'Entities', href: entities.index() }],
};
