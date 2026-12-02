import { router } from '@inertiajs/react';
import { ChevronDown, Download } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { NativeSelect } from '@/components/ui/native-select';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { useTrans } from '@/hooks/use-trans';
import { monthName } from '@/lib/intl';
import { Combobox } from '@/components/ui/combobox';

export type PnlFilters = {
    entity: number | 'all';
    year: number;
    month: number;
    mode: 'month' | 'ytd';
    version: number | null;
    from: string;
    to: string;
};

export type PnlFilterProps = {
    filters: PnlFilters;
    entities: { id: number; code: string; name: string }[];
    versions: { id: number; year: number; name: string; status: string }[];
    canConsolidate: boolean;
};

/** Period / entity / budget pickers shared by the P&L screens. */
export function PnlFilterBar({
    url,
    filters,
    entities,
    versions,
    canConsolidate,
    showEntity = true,
    exportUrl,
}: PnlFilterProps & { url: string; showEntity?: boolean; exportUrl?: string }) {
    const { t, locale } = useTrans();
    const go = (patch: Partial<PnlFilters>) => {
        // A budget chosen for one year does not carry over to another.
        const next = {
            ...filters,
            ...(patch.year !== undefined && patch.year !== filters.year
                ? { version: null }
                : {}),
            ...patch,
        };
        router.get(
            url,
            {
                entity: next.entity,
                year: next.year,
                month: next.month,
                mode: next.mode,
                ...(next.version ? { version: next.version } : {}),
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };
    const year = new Date().getFullYear();

    return (
        <div className="flex flex-wrap items-center gap-2">
            {showEntity && (
                <Combobox
                    aria-label={t('Entity')}
                    className="w-56"
                    value={String(filters.entity)}
                    options={[
                        ...(canConsolidate
                            ? [
                                  {
                                      value: 'all',
                                      label: t('Holding (consolidated)'),
                                  },
                              ]
                            : []),
                        ...entities.map((e) => ({
                            value: String(e.id),
                            label: e.name,
                            hint: e.code,
                        })),
                    ]}
                    onChange={(v) =>
                        go({ entity: v === 'all' ? 'all' : Number(v) })
                    }
                />
            )}
            <NativeSelect
                aria-label={t('Month')}
                className="w-36"
                value={filters.month}
                onChange={(e) => go({ month: Number(e.target.value) })}
            >
                {Array.from({ length: 12 }, (_, i) => (
                    <option key={i + 1} value={i + 1}>
                        {monthName(i + 1, locale)}
                    </option>
                ))}
            </NativeSelect>
            <NativeSelect
                aria-label={t('Year')}
                className="w-28"
                value={filters.year}
                onChange={(e) => go({ year: Number(e.target.value) })}
            >
                {Array.from({ length: 7 }, (_, i) => year + 1 - i).map((y) => (
                    <option key={y} value={y}>
                        {y}
                    </option>
                ))}
            </NativeSelect>
            <ToggleGroup
                type="single"
                variant="outline"
                value={filters.mode}
                onValueChange={(v) =>
                    v && go({ mode: v as PnlFilters['mode'] })
                }
            >
                <ToggleGroupItem value="month">{t('Month')}</ToggleGroupItem>
                <ToggleGroupItem value="ytd">
                    {t('Year to date')}
                </ToggleGroupItem>
            </ToggleGroup>
            {versions.length > 0 && (
                <NativeSelect
                    aria-label={t('Budget')}
                    className="w-56"
                    value={filters.version ?? ''}
                    onChange={(e) =>
                        go({
                            version: e.target.value
                                ? Number(e.target.value)
                                : null,
                        })
                    }
                >
                    <option value="">{t('Budget of the fiscal year')}</option>
                    {versions.map((v) => (
                        <option key={v.id} value={v.id}>
                            {v.name} ({v.year})
                        </option>
                    ))}
                </NativeSelect>
            )}
            {exportUrl && (
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button variant="outline" size="sm">
                            <Download />
                            {t('Download')}
                            <ChevronDown />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        {(
                            [
                                ['xlsx', t('Excel')],
                                ['csv', t('CSV')],
                                ['pdf', t('PDF')],
                            ] as const
                        ).map(([format, label]) => (
                            <DropdownMenuItem key={format} asChild>
                                <a href={withFormat(exportUrl, format)}>
                                    {label}
                                </a>
                            </DropdownMenuItem>
                        ))}
                    </DropdownMenuContent>
                </DropdownMenu>
            )}
        </div>
    );
}

/** The export link for one file format. */
function withFormat(url: string, format: 'xlsx' | 'csv' | 'pdf'): string {
    return `${url}${url.includes('?') ? '&' : '?'}format=${format}`;
}

/** Query string for links that keep the current filters. */
export function filterQuery(f: PnlFilters): Record<string, string | number> {
    return {
        entity: f.entity,
        year: f.year,
        month: f.month,
        mode: f.mode,
        ...(f.version ? { version: f.version } : {}),
    };
}
