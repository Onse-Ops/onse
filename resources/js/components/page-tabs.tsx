import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { cn } from '@/lib/utils';

export type PageTab = { key: string; label: string; count?: number };

/**
 * The current tab, kept in the URL (`?tab=`) so a reload or a form's
 * redirect back keeps it. An unknown or unavailable tab falls back to the
 * first one, whose key is left out of the URL.
 */
export function usePageTab(tabs: PageTab[]): [string, (key: string) => void] {
    const { url } = usePage();
    const first = tabs[0]?.key ?? '';
    const requested = new URLSearchParams(url.split('?')[1] ?? '').get('tab');
    const [tab, setTab] = useState(
        requested && tabs.some((x) => x.key === requested) ? requested : first,
    );
    const selectTab = (key: string) => {
        setTab(key);
        const next = new URL(window.location.href);
        if (key === first) {
            next.searchParams.delete('tab');
        } else {
            next.searchParams.set('tab', key);
        }
        window.history.replaceState(window.history.state, '', next);
    };

    return [tab, selectTab];
}

/**
 * A record page's own tabs (company, counterparty), under the section
 * tabs. The page keeps the current tab in the URL (`?tab=`).
 */
export function PageTabs({
    tabs,
    current,
    onChange,
}: {
    tabs: PageTab[];
    current: string;
    onChange: (key: string) => void;
}) {
    return (
        <div role="tablist" className="flex gap-5 overflow-x-auto border-b">
            {tabs.map((x) => {
                const active = x.key === current;

                return (
                    <button
                        key={x.key}
                        type="button"
                        role="tab"
                        aria-selected={active}
                        onClick={() => onChange(x.key)}
                        className={cn(
                            '-mb-px inline-flex h-9 shrink-0 items-center gap-1.5 border-b-2 text-sm font-medium transition-colors outline-none focus-visible:text-foreground pointer-coarse:h-11',
                            active
                                ? 'border-foreground text-foreground'
                                : 'border-transparent text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {x.label}
                        {!!x.count && (
                            <span className="rounded-full bg-muted px-1.5 text-xs text-muted-foreground tabular-nums">
                                {x.count}
                            </span>
                        )}
                    </button>
                );
            })}
        </div>
    );
}
