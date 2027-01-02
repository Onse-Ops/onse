import { Head, router } from '@inertiajs/react';
import { X } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import {
    ActivityList,
    useActivityLabels,
    type ActivityRow,
} from '@/components/activity/activity-list';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { useTrans } from '@/hooks/use-trans';
import activity from '@/routes/activity';
import type { Paginated } from '@/types';

type Filters = {
    area: string | null;
    entity: number | null;
    causer: number | null;
    person: number | null;
    event: string | null;
    from: string | null;
    to: string | null;
    q: string | null;
    subject: string | null;
};

type Props = {
    activities: Paginated<ActivityRow>;
    filters: Filters;
    areas: string[];
    staff: boolean;
    entities: { id: number; code: string; name: string }[];
    users: { id: number; name: string }[];
    personName: string | null;
    subjectLabel: string | null;
};

export default function ActivityIndex({
    activities,
    filters,
    areas,
    staff,
    entities,
    users,
    personName,
    subjectLabel,
}: Props) {
    const { t } = useTrans();
    const labels = useActivityLabels();
    const [q, setQ] = useState(filters.q ?? '');
    const codes = Object.fromEntries(entities.map((e) => [e.id, e.code]));

    const apply = (next: Partial<Filters>) =>
        router.get(
            activity.index.url(),
            Object.fromEntries(
                Object.entries({ ...filters, ...next }).filter(
                    ([, v]) => v !== null && v !== '',
                ),
            ),
            { preserveState: true, replace: true, preserveScroll: true },
        );
    const search = (e: FormEvent) => {
        e.preventDefault();
        apply({ q: q.trim() || null });
    };
    const anyFilter = Object.values(filters).some((v) => v !== null);

    return (
        <>
            <Head title={t('Activity')} />
            <div className="flex max-w-5xl flex-col gap-6 p-4">
                <PageHeader
                    title={t('Activity')}
                    description={
                        staff
                            ? t(
                                  'Every change: who did what, when and where. You see the areas and companies you have access to.',
                              )
                            : t(
                                  'What you did and what happened to your records, contracts and pay.',
                              )
                    }
                />

                <div className="flex flex-col gap-3">
                    {staff && (
                        <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                            <NativeSelect
                                aria-label={t('Area')}
                                value={filters.area ?? ''}
                                onChange={(e) =>
                                    apply({ area: e.target.value || null })
                                }
                            >
                                <option value="">{t('All areas')}</option>
                                {areas.map((a) => (
                                    <option key={a} value={a}>
                                        {labels.areas[a] ?? a}
                                    </option>
                                ))}
                            </NativeSelect>
                            <NativeSelect
                                aria-label={t('Entity')}
                                value={filters.entity ?? ''}
                                onChange={(e) =>
                                    apply({
                                        entity: e.target.value
                                            ? Number(e.target.value)
                                            : null,
                                    })
                                }
                            >
                                <option value="">{t('All entities')}</option>
                                {entities.map((e) => (
                                    <option key={e.id} value={e.id}>
                                        {e.code} — {e.name}
                                    </option>
                                ))}
                            </NativeSelect>
                            <NativeSelect
                                aria-label={t('User')}
                                value={filters.causer ?? ''}
                                onChange={(e) =>
                                    apply({
                                        causer: e.target.value
                                            ? Number(e.target.value)
                                            : null,
                                    })
                                }
                            >
                                <option value="">{t('Anyone')}</option>
                                {users.map((u) => (
                                    <option key={u.id} value={u.id}>
                                        {u.name}
                                    </option>
                                ))}
                            </NativeSelect>
                            <NativeSelect
                                aria-label={t('Event')}
                                value={filters.event ?? ''}
                                onChange={(e) =>
                                    apply({ event: e.target.value || null })
                                }
                            >
                                <option value="">{t('All events')}</option>
                                {Object.entries(labels.events)
                                    .sort((a, b) => a[1].localeCompare(b[1]))
                                    .map(([value, label]) => (
                                        <option key={value} value={value}>
                                            {label}
                                        </option>
                                    ))}
                            </NativeSelect>
                        </div>
                    )}
                    <div className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_10rem_10rem]">
                        <form onSubmit={search} className="min-w-0">
                            <Input
                                type="search"
                                aria-label={t('Search')}
                                placeholder={t('Search by name or event…')}
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                            />
                        </form>
                        <Input
                            type="date"
                            aria-label={t('From')}
                            className="w-full min-w-0 appearance-none"
                            value={filters.from ?? ''}
                            onChange={(e) =>
                                apply({ from: e.target.value || null })
                            }
                        />
                        <Input
                            type="date"
                            aria-label={t('To')}
                            className="w-full min-w-0 appearance-none"
                            value={filters.to ?? ''}
                            onChange={(e) =>
                                apply({ to: e.target.value || null })
                            }
                        />
                    </div>
                    {(filters.person || filters.subject || anyFilter) && (
                        <div className="flex flex-wrap items-center gap-2 text-sm">
                            {filters.person && (
                                <Chip
                                    label={t('About :name', {
                                        name:
                                            personName ?? `#${filters.person}`,
                                    })}
                                    onClear={() => apply({ person: null })}
                                />
                            )}
                            {filters.subject && (
                                <Chip
                                    label={t('History of :name', {
                                        name: subjectLabel ?? filters.subject,
                                    })}
                                    onClear={() => apply({ subject: null })}
                                />
                            )}
                            {anyFilter && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => {
                                        setQ('');
                                        router.get(activity.index.url());
                                    }}
                                >
                                    {t('Clear filters')}
                                </Button>
                            )}
                        </div>
                    )}
                </div>

                <div className="surface px-4">
                    <ActivityList
                        rows={activities.data}
                        entityCodes={codes}
                        empty={
                            anyFilter
                                ? t('Nothing matches these filters.')
                                : undefined
                        }
                    />
                </div>
                <Pagination page={activities} />
            </div>
        </>
    );
}

function Chip({ label, onClear }: { label: string; onClear: () => void }) {
    const { t } = useTrans();

    return (
        <span className="inline-flex items-center gap-1 rounded-full bg-muted py-1 pr-1 pl-3">
            {label}
            <button
                type="button"
                onClick={onClear}
                aria-label={t('Remove filter')}
                className="inline-flex items-center justify-center rounded-full p-0.5 hover:bg-background pointer-coarse:size-10"
            >
                <X className="size-3.5" />
            </button>
        </span>
    );
}

ActivityIndex.layout = {
    breadcrumbs: [{ title: 'Activity', href: activity.index() }],
};
