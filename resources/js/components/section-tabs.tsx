import { Link, usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useNavigation } from '@/hooks/use-navigation';
import { locate, pathOf } from '@/lib/navigation';
import { cn } from '@/lib/utils';

/** The current section and page when the section has tabs and this is one of them, else null. */
export function useSectionTabs() {
    const { navTab } = usePage<{ navTab?: string }>().props;
    const { currentUrl } = useCurrentUrl();
    const nav = useNavigation();
    const current = locate(
        [...nav.main.flatMap((g) => g.sections), ...nav.footer],
        currentUrl,
        navTab,
    );

    // Tabs belong to the section's own screens. A record inside one (an
    // entity, an invoice, a form) is its own page: its title leads and the
    // breadcrumb leads back, so it never shows two rows of tabs.
    return current === null ||
        current.section.pages.length < 2 ||
        currentUrl !== pathOf(current.page.href)
        ? null
        : current;
}

/**
 * The section's title with its related screens as tabs underneath (e.g.
 * Reports: P&L, P&L by entity, Trial balance…), so the sidebar stays short.
 * The page's own PageHeader then becomes a subheading.
 */
export function SectionTabs() {
    const current = useSectionTabs();
    const list = useRef<HTMLUListElement>(null);
    const page = current?.page.title;

    // A row of tabs wider than the screen starts at the open one.
    useEffect(() => {
        const ul = list.current;
        const open = ul?.querySelector<HTMLElement>('[aria-current]');

        if (ul && open) {
            ul.scrollLeft =
                open.offsetLeft - (ul.clientWidth - open.offsetWidth) / 2;
        }
    }, [page]);

    if (current === null) {
        return null;
    }

    return (
        <div className="px-4 pt-4">
            <h1 className="text-[1.75rem] leading-tight font-semibold tracking-[-0.02em]">
                {current.section.title}
            </h1>
            <nav aria-label={current.section.title} className="mt-3 border-b">
                <ul
                    ref={list}
                    className="relative -mb-px flex gap-5 overflow-x-auto"
                >
                    {current.section.pages.map((page, i, all) => {
                        const active = page === current.page;
                        // A wider gap where a new group of tabs starts (access vs books).
                        const newGroup =
                            i > 0 && page.group !== all[i - 1].group;

                        return (
                            <li
                                key={page.title}
                                className={cn('shrink-0', newGroup && 'ms-6')}
                            >
                                <Link
                                    href={page.href}
                                    prefetch
                                    aria-current={active ? 'page' : undefined}
                                    className={cn(
                                        'inline-flex h-9 items-center border-b-2 text-sm font-medium transition-colors pointer-coarse:h-11',
                                        active
                                            ? 'border-primary text-primary'
                                            : 'border-transparent text-muted-foreground hover:text-foreground',
                                    )}
                                >
                                    {page.title}
                                    {!!page.badge && page.badge > 0 && (
                                        <span className="ms-1.5 rounded-full bg-muted px-1.5 text-xs leading-5 font-medium text-foreground tabular-nums">
                                            {page.badge > 99
                                                ? '99+'
                                                : page.badge}
                                        </span>
                                    )}
                                </Link>
                            </li>
                        );
                    })}
                </ul>
            </nav>
        </div>
    );
}
