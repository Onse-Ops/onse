import { Command as Cmdk } from 'cmdk';
import { Check, ChevronDown, Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { useTrans } from '@/hooks/use-trans';
import { cn } from '@/lib/utils';

export type ComboboxOption = {
    value: string;
    label: string;
    /** Secondary text, e.g. a currency or code; searchable too. */
    hint?: string;
    group?: string;
};

type Props = {
    id?: string;
    value: string;
    onChange: (value: string) => void;
    options: ComboboxOption[];
    placeholder?: string;
    searchPlaceholder?: string;
    /** Adds a choice that clears the value ("None" unless clearLabel says otherwise). */
    clearable?: boolean;
    clearLabel?: string;
    disabled?: boolean;
    /** Offers "Add “query”" when nothing matches exactly. */
    onCreate?: (query: string) => void;
    createLabel?: (query: string) => string;
    className?: string;
    title?: string;
    'aria-label'?: string;
    'aria-invalid'?: boolean;
};

/**
 * A select with search (type to filter, arrows + Enter to choose). Same
 * value/onChange contract as NativeSelect so forms switch over easily.
 */
export function Combobox({ id, value, onChange, options, placeholder, searchPlaceholder, clearable, clearLabel, disabled, onCreate, createLabel, className, title, ...aria }: Props) {
    const { t } = useTrans();
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const selected = options.find((o) => o.value === value);
    const groups = useMemo(() => {
        const map = new Map<string, ComboboxOption[]>();
        for (const o of options) {
            const key = o.group ?? '';
            map.set(key, [...(map.get(key) ?? []), o]);
        }

        return [...map.entries()];
    }, [options]);
    const exact = options.some((o) => o.label.toLowerCase() === query.trim().toLowerCase());

    const choose = (v: string) => {
        onChange(v);
        setOpen(false);
        setQuery('');
    };

    return (
        <Popover open={open} onOpenChange={(o) => { setOpen(o); if (!o) setQuery(''); }}>
            <PopoverTrigger asChild disabled={disabled}>
                <button
                    id={id}
                    type="button"
                    role="combobox"
                    aria-expanded={open}
                    title={title}
                    aria-label={aria['aria-label']}
                    aria-invalid={aria['aria-invalid']}
                    className={cn(
                        'flex h-9 w-full min-w-0 items-center justify-between gap-2 rounded-md border border-input bg-transparent px-3 py-1 text-start text-base shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50 aria-invalid:border-destructive md:text-sm dark:bg-input/30',
                        className,
                    )}
                >
                    <span className={cn('truncate', !selected && 'text-muted-foreground')}>
                        {selected ? selected.label : (placeholder ?? t('Choose…'))}
                        {selected?.hint && <span className="ms-1.5 text-muted-foreground">{selected.hint}</span>}
                    </span>
                    <ChevronDown className="size-4 shrink-0 text-[#888]" aria-hidden />
                </button>
            </PopoverTrigger>
            <PopoverContent className="w-(--radix-popover-trigger-width) min-w-64 p-0">
                <Cmdk
                    // Match on label and hint, case-insensitively.
                    filter={(itemValue, search) => (itemValue.toLowerCase().includes(search.toLowerCase()) ? 1 : 0)}
                >
                    <Cmdk.Input
                        value={query}
                        onValueChange={setQuery}
                        placeholder={searchPlaceholder ?? t('Search…')}
                        className="h-9 w-full border-b bg-transparent px-3 text-sm outline-none placeholder:text-muted-foreground"
                    />
                    <Cmdk.List className="max-h-72 overflow-y-auto p-1">
                        <Cmdk.Empty className="px-2 py-3 text-sm text-muted-foreground">{t('Nothing found.')}</Cmdk.Empty>
                        {clearable && (
                            <Item key="__none" value={`__none ${clearLabel ?? t('None')}`} onSelect={() => choose('')} selected={value === ''}>
                                <span className="text-muted-foreground">{clearLabel ?? t('None')}</span>
                            </Item>
                        )}
                        {groups.map(([group, items]) => (
                            <Cmdk.Group key={group || '__all'} heading={group || undefined} className="[&_[cmdk-group-heading]]:px-2 [&_[cmdk-group-heading]]:py-1.5 [&_[cmdk-group-heading]]:text-xs [&_[cmdk-group-heading]]:text-muted-foreground">
                                {items.map((o) => (
                                    <Item key={o.value} value={`${o.label} ${o.hint ?? ''} ${o.value}`} onSelect={() => choose(o.value)} selected={o.value === value}>
                                        <span className="truncate" title={o.label}>{o.label}</span>
                                        {o.hint && <span className="ms-auto shrink-0 text-xs text-muted-foreground">{o.hint}</span>}
                                    </Item>
                                ))}
                            </Cmdk.Group>
                        ))}
                        {onCreate && query.trim() !== '' && !exact && (
                            <Item
                                key="__create"
                                value={`__create ${query}`}
                                onSelect={() => {
                                    onCreate(query.trim());
                                    setOpen(false);
                                    setQuery('');
                                }}
                            >
                                <Plus className="size-4" aria-hidden />
                                {createLabel ? createLabel(query.trim()) : t('Add “:name”', { name: query.trim() })}
                            </Item>
                        )}
                    </Cmdk.List>
                </Cmdk>
            </PopoverContent>
        </Popover>
    );
}

function Item({ children, value, onSelect, selected = false }: { children: React.ReactNode; value: string; onSelect: () => void; selected?: boolean }) {
    return (
        <Cmdk.Item
            value={value}
            onSelect={onSelect}
            className="flex cursor-default items-center gap-2 rounded-sm px-2 py-1.5 text-sm outline-none select-none data-[selected=true]:bg-accent data-[selected=true]:text-accent-foreground"
        >
            <Check className={cn('size-4 shrink-0', selected ? 'opacity-100' : 'opacity-0')} aria-hidden />
            {children}
        </Cmdk.Item>
    );
}
