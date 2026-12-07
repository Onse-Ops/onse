import { Link, usePage } from '@inertiajs/react';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useTrans } from '@/hooks/use-trans';
import { buildNavigation, locate } from '@/lib/navigation';
import { cn } from '@/lib/utils';

/**
 * Related screens of the current section as tabs (e.g. Reports: P&L,
 * P&L by entity, Trial balance…), so the sidebar stays short.
 */
export function SectionTabs() {
    const { t } = useTrans();
    const { auth, inboxCount, timeOffCount, navTab } = usePage<{
        inboxCount?: number;
        timeOffCount?: number;
        navTab?: string;
    }>().props;
    const { currentUrl } = useCurrentUrl();
    const nav = buildNavigation(
        t,
        auth.can,
        inboxCount ?? 0,
        timeOffCount ?? 0,
    );
    const current = locate(
        [...nav.main.flatMap((g) => g.sections), ...nav.footer],
        currentUrl,
        navTab,
    );

    if (current === null || current.section.pages.length < 2) {
        return null;
    }

    return (
        <nav aria-label={current.section.title} className="border-b px-4">
            <ul className="-mb-px flex gap-4 overflow-x-auto">
                {current.section.pages.map((page, i, all) => {
                    const active = page === current.page;
                    // A wider gap where a new group of tabs starts (access vs books).
                    const newGroup = i > 0 && page.group !== all[i - 1].group;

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
                                    'inline-flex h-10 items-center border-b-2 text-sm transition-colors',
                                    active
                                        ? 'border-primary font-medium text-foreground'
                                        : 'border-transparent text-muted-foreground hover:text-foreground',
                                )}
                            >
                                {page.title}
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}
