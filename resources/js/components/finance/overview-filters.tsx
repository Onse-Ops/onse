import { router } from '@inertiajs/react';
import { Download } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import { DateRangeChip } from '@/components/filters';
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

    return (
        <div className="flex flex-wrap items-center gap-2">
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
                <div className="flex items-center gap-2">
                    <Label htmlFor="ov-asof" className="text-sm">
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
                <DateRangeChip
                    from={query.from}
                    to={query.to}
                    presets={presets}
                    allTime={allTime}
                    clearable={allTime}
                    onChange={(r) => go(r)}
                />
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
