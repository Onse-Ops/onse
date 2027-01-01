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
import { useModules } from '@/hooks/use-modules';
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
    /** For people the viewer manages who work for us or can sign in. */
    onboarding: Onboarding | null;
};

type Onboarding = {
    profile: { done: number; total: number };
    identity: 'missing' | 'unverified' | 'verified';
    /** Null while employment is off. */
    payout: 'missing' | 'pending' | 'approved' | null;
    toSign: number;
    waitingOn: 'person' | 'hr' | null;
};

type Props = {
    persons: Paginated<PersonRow>;
    filters: { search: string; archived: boolean; pending: boolean };
    currentEntity: { id: number; code: string } | null;
    canManage: boolean;
    canAdd: boolean;
};

export default function PersonsIndex({
    persons: page,
    filters,
    currentEntity,
    canManage,
    canAdd,
}: Props) {
    const { t, locale } = useTrans();
    const structure = useModules()('structure');
    const [search, setSearch] = useState(filters.search);

    const apply = (next: { archived?: boolean; pending?: boolean }) =>
        router.get(
            persons.index().url,
            {
                search: search || undefined,
                archived: (next.archived ?? filters.archived) ? 1 : undefined,
                pending: (next.pending ?? filters.pending) ? 1 : undefined,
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
                        'Shareholders, officers, employees and contractors.',
                    )}
                    actions={
                        canAdd && (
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
                    {canManage && (
                        <label className="flex items-center gap-2 text-sm">
                            <Checkbox
                                checked={filters.pending}
                                onCheckedChange={(v) =>
                                    apply({ pending: v === true })
                                }
                            />
                            {t('Onboarding not finished')}
                        </label>
                    )}
                </form>

                <div className="surface">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>{t('Name')}</TableHead>
                                <TableHead>{t('Citizenship')}</TableHead>
                                {structure && (
                                    <>
                                        <TableHead>
                                            {t('Current roles')}
                                        </TableHead>
                                        <TableHead>
                                            {t('Shareholdings')}
                                        </TableHead>
                                    </>
                                )}
                                {canManage && (
                                    <TableHead>{t('Onboarding')}</TableHead>
                                )}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {page.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={
                                            2 +
                                            (structure ? 2 : 0) +
                                            (canManage ? 1 : 0)
                                        }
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
                                    {structure && (
                                        <>
                                            <TableCell className="tabular-nums">
                                                {p.activeRolesCount}
                                            </TableCell>
                                            <TableCell className="tabular-nums">
                                                {p.activeShareholdingsCount}
                                            </TableCell>
                                        </>
                                    )}
                                    {canManage && (
                                        <TableCell>
                                            {p.onboarding ? (
                                                <OnboardingStatus
                                                    o={p.onboarding}
                                                />
                                            ) : (
                                                <span className="text-muted-foreground">
                                                    —
                                                </span>
                                            )}
                                        </TableCell>
                                    )}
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

/** Whose move it is, and what is still open. */
function OnboardingStatus({ o }: { o: Onboarding }) {
    const { t } = useTrans();
    const open: { text: string; hr: boolean }[] = [];
    if (o.profile.done < o.profile.total) {
        open.push({
            text: t('Profile :done/:total', {
                done: o.profile.done,
                total: o.profile.total,
            }),
            hr: false,
        });
    }
    if (o.identity === 'missing') {
        open.push({ text: t('No ID document'), hr: false });
    } else if (o.identity === 'unverified') {
        open.push({ text: t('ID to verify'), hr: true });
    }
    if (o.payout === 'missing') {
        open.push({ text: t('No payout details'), hr: false });
    } else if (o.payout === 'pending') {
        open.push({ text: t('Payout to approve'), hr: true });
    }
    if (o.toSign > 0) {
        open.push({
            text: t(':n to sign', { n: o.toSign }),
            hr: false,
        });
    }

    return (
        <div className="flex flex-col items-start gap-1">
            {o.waitingOn === null ? (
                <Badge variant="outline" className="text-emerald-600">
                    {t('Done')}
                </Badge>
            ) : (
                <Badge
                    variant="outline"
                    className={
                        o.waitingOn === 'hr'
                            ? 'text-sky-600 dark:text-sky-400'
                            : 'text-amber-600 dark:text-amber-400'
                    }
                >
                    {o.waitingOn === 'hr'
                        ? t('Waiting on HR')
                        : t('Waiting on them')}
                </Badge>
            )}
            {open.length > 0 && (
                <div className="text-xs text-muted-foreground">
                    {open.map((i, n) => (
                        <span
                            key={n}
                            className={
                                i.hr
                                    ? 'text-sky-600 dark:text-sky-400'
                                    : undefined
                            }
                        >
                            {n > 0 && ' · '}
                            {i.text}
                        </span>
                    ))}
                </div>
            )}
        </div>
    );
}

PersonsIndex.layout = {
    breadcrumbs: [{ title: 'Directory', href: persons.index() }],
};
