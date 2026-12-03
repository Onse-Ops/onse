import { router } from '@inertiajs/react';
import { Download } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { Combobox } from '@/components/ui/combobox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/hooks/use-trans';

export type OverviewEntityProps = {
    entities: { id: number; code: string; name: string }[];
    canConsolidate: boolean;
    currency: string;
};

type Query = Record<string, string | number | null | undefined>;

const clean = (q: Query) =>
    Object.fromEntries(
        Object.entries(q).filter(
            ([, v]) => v !== null && v !== undefined && v !== '',
        ),
    ) as Record<string, string | number>;

/** A link to the same report as CSV. */
export function csvUrl(url: string, query: Query): string {
    const params = new URLSearchParams(
        Object.entries(clean({ ...query, format: 'csv' })).map(([k, v]) => [
            k,
            String(v),
        ]),
    );

    return `${url}?${params.toString()}`;
}

/**
 * Entity (or the whole holding) and period pickers of the overview reports,
 * plus the CSV download. Pass `asOf` for a single-day report.
 */
export function OverviewFilters({
    url,
    query,
    entities,
    canConsolidate,
    presets = true,
    allTime = false,
    dates = true,
    children,
}: OverviewEntityProps & {
    url: string;
    query: {
        entity: number | 'all';
        from?: string;
        to?: string;
        as_of?: string;
        months?: number;
    };
    presets?: boolean;
    /** Show the from/to pickers (off for a report with its own period control). */
    dates?: boolean;
    /** Extra controls before the download button. */
    children?: ReactNode;
    /** Offer "All time" (the server's default start). */
    allTime?: boolean;
}) {
    const { t } = useTrans();
    const go = (patch: Query) =>
        router.get(url, clean({ ...query, ...patch }), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });

    const today = new Date();
    const iso = (d: Date) =>
        `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
    const y = today.getFullYear();
    const m = today.getMonth();
    const ranges: { label: string; from: string; to: string }[] = [
        {
            label: t('This month'),
            from: iso(new Date(y, m, 1)),
            to: iso(today),
        },
        {
            label: t('Last month'),
            from: iso(new Date(y, m - 1, 1)),
            to: iso(new Date(y, m, 0)),
        },
        { label: t('This year'), from: `${y}-01-01`, to: iso(today) },
        { label: t('Last year'), from: `${y - 1}-01-01`, to: `${y - 1}-12-31` },
    ];

    return (
        <div className="flex flex-wrap items-end gap-3">
            <Combobox
                aria-label={t('Entity')}
                className="w-56"
                value={String(query.entity)}
                options={[
                    ...(canConsolidate
                        ? [{ value: 'all', label: t('Holding (consolidated)') }]
                        : []),
                    ...entities.map((e) => ({
                        value: String(e.id),
                        label: e.name,
                        hint: e.code,
                    })),
                ]}
                onChange={(v) => v && go({ entity: v })}
            />
            {query.as_of !== undefined ? (
                <div className="grid gap-1">
                    <Label htmlFor="ov-asof" className="text-xs">
                        {t('As of')}
                    </Label>
                    <Input
                        id="ov-asof"
                        type="date"
                        className="h-9 w-40"
                        value={query.as_of}
                        onChange={(e) => go({ as_of: e.target.value || null })}
                    />
                </div>
            ) : dates ? (
                <>
                    <div className="grid gap-1">
                        <Label htmlFor="ov-from" className="text-xs">
                            {t('From')}
                        </Label>
                        <Input
                            id="ov-from"
                            type="date"
                            className="h-9 w-40"
                            value={query.from ?? ''}
                            onChange={(e) =>
                                go({ from: e.target.value || null })
                            }
                        />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="ov-to" className="text-xs">
                            {t('To')}
                        </Label>
                        <Input
                            id="ov-to"
                            type="date"
                            className="h-9 w-40"
                            value={query.to ?? ''}
                            onChange={(e) => go({ to: e.target.value || null })}
                        />
                    </div>
                    {presets && (
                        <div className="flex flex-wrap gap-1">
                            {ranges.map((r) => (
                                <Button
                                    key={r.label}
                                    variant={
                                        query.from === r.from &&
                                        query.to === r.to
                                            ? 'secondary'
                                            : 'ghost'
                                    }
                                    size="sm"
                                    onClick={() =>
                                        go({ from: r.from, to: r.to })
                                    }
                                >
                                    {r.label}
                                </Button>
                            ))}
                            {allTime && (
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => go({ from: null, to: null })}
                                >
                                    {t('All time')}
                                </Button>
                            )}
                        </div>
                    )}
                </>
            ) : null}
            {children}
            <Button variant="outline" size="sm" className="ml-auto" asChild>
                <a href={csvUrl(url, query)}>
                    <Download />
                    CSV
                </a>
            </Button>
        </div>
    );
}

/** A small "missing exchange rates" note under a report. */
export function MissingRates({ rates }: { rates: string[] }) {
    const { t } = useTrans();
    if (rates.length === 0) {
        return null;
    }

    return (
        <p className="text-xs text-muted-foreground">
            {t('Missing exchange rates (left out): :rates', {
                rates: rates.join(', '),
            })}
        </p>
    );
}
