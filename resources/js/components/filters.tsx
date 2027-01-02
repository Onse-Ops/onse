import { CalendarDays, ChevronDown, X } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import { useTrans } from '@/hooks/use-trans';
import { formatDate } from '@/lib/intl';
import { cn } from '@/lib/utils';

/**
 * One choice out of a few (All · Draft · Posted) as a row of chips, the
 * active one outlined. For short fixed lists only; longer ones stay selects.
 */
export function FilterChips<T extends string>({
    label,
    value,
    options,
    onChange,
    className,
}: {
    label: string;
    value: T;
    options: { value: T; label: string }[];
    onChange: (value: T) => void;
    className?: string;
}) {
    return (
        <div
            role="group"
            aria-label={label}
            className={cn('flex flex-wrap gap-1.5', className)}
        >
            {options.map((o) => {
                const active = o.value === value;

                return (
                    <button
                        key={o.value}
                        type="button"
                        data-slot="filter-chip"
                        aria-pressed={active}
                        onClick={() => onChange(o.value)}
                        className={cn(
                            'h-8 rounded-md border px-3 text-sm font-medium transition-colors outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50',
                            active
                                ? 'border-foreground/80 bg-card text-foreground shadow-[inset_0_0_0_1px] shadow-foreground/80'
                                : 'border-border bg-card text-foreground/80 hover:bg-accent hover:text-foreground',
                        )}
                    >
                        {o.label}
                    </button>
                );
            })}
        </div>
    );
}

const iso = (d: Date) =>
    `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

/** This month, last month, this year, last year — from today. */
export function useDateRanges() {
    const { t } = useTrans();
    const today = new Date();
    const y = today.getFullYear();
    const m = today.getMonth();

    return [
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
}

/**
 * The period as one chip ("Period  1 Nov 2026 → 30 Nov 2026"); it opens the
 * from/to pickers and the usual presets. Empty, it reads "+ Period".
 */
export function DateRangeChip({
    from,
    to,
    onChange,
    presets = true,
    allTime = false,
    clearable = true,
}: {
    from: string | null | undefined;
    to: string | null | undefined;
    onChange: (range: { from: string | null; to: string | null }) => void;
    presets?: boolean;
    /** Offer "All time" (clears both ends). */
    allTime?: boolean;
    /** Offer a clear button on the chip itself. */
    clearable?: boolean;
}) {
    const { t, locale } = useTrans();
    const [open, setOpen] = useState(false);
    const ranges = useDateRanges();
    const set = !!(from || to);
    const preset = ranges.find((r) => r.from === from && r.to === to);
    const text = preset
        ? preset.label
        : `${from ? formatDate(from, locale) : '…'} → ${to ? formatDate(to, locale) : '…'}`;

    return (
        <div
            className={cn(
                'inline-flex h-8 items-center rounded-md border bg-card text-sm pointer-coarse:h-11',
                !set && 'border-dashed',
            )}
        >
            <Popover open={open} onOpenChange={setOpen}>
                <PopoverTrigger asChild>
                    <button
                        type="button"
                        className="inline-flex h-full items-center gap-1.5 rounded-md px-2.5 font-medium outline-none hover:bg-accent focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    >
                        <CalendarDays className="size-3.5 text-muted-foreground" />
                        {t('Period')}
                        {set && (
                            <>
                                <span className="h-4 w-px bg-border" />
                                <span className="text-primary">{text}</span>
                            </>
                        )}
                        <ChevronDown className="size-3.5 text-muted-foreground" />
                    </button>
                </PopoverTrigger>
                <PopoverContent className="w-auto space-y-3 p-3">
                    <div className="flex gap-2 max-sm:flex-col">
                        <div className="grid gap-1">
                            <Label htmlFor="range-from" className="text-xs">
                                {t('From')}
                            </Label>
                            <Input
                                id="range-from"
                                type="date"
                                className="h-9 w-40"
                                value={from ?? ''}
                                onChange={(e) =>
                                    onChange({
                                        from: e.target.value || null,
                                        to: to ?? null,
                                    })
                                }
                            />
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="range-to" className="text-xs">
                                {t('To')}
                            </Label>
                            <Input
                                id="range-to"
                                type="date"
                                className="h-9 w-40"
                                value={to ?? ''}
                                onChange={(e) =>
                                    onChange({
                                        from: from ?? null,
                                        to: e.target.value || null,
                                    })
                                }
                            />
                        </div>
                    </div>
                    {presets && (
                        <div className="flex flex-wrap gap-1">
                            {ranges.map((r) => (
                                <Button
                                    key={r.label}
                                    variant={
                                        r === preset ? 'secondary' : 'ghost'
                                    }
                                    size="sm"
                                    onClick={() => {
                                        onChange({ from: r.from, to: r.to });
                                        setOpen(false);
                                    }}
                                >
                                    {r.label}
                                </Button>
                            ))}
                            {allTime && (
                                <Button
                                    variant={set ? 'ghost' : 'secondary'}
                                    size="sm"
                                    onClick={() => {
                                        onChange({ from: null, to: null });
                                        setOpen(false);
                                    }}
                                >
                                    {t('All time')}
                                </Button>
                            )}
                        </div>
                    )}
                </PopoverContent>
            </Popover>
            {set && clearable && (
                <button
                    type="button"
                    aria-label={t('Clear')}
                    onClick={() => onChange({ from: null, to: null })}
                    className="me-1 inline-flex size-6 items-center justify-center rounded text-muted-foreground outline-none hover:bg-accent hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 pointer-coarse:size-10"
                >
                    <X className="size-3.5" />
                </button>
            )}
        </div>
    );
}
