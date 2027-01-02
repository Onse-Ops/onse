import { Link, usePage } from '@inertiajs/react';
import { ChevronLeft } from 'lucide-react';
import { Breadcrumbs } from '@/components/breadcrumbs';
import { EntitySwitcher } from '@/components/entity-switcher';
import { useSectionTabs } from '@/components/section-tabs';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useTrans } from '@/hooks/use-trans';
import { pathOf } from '@/lib/navigation';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

export function AppSidebarHeader({
    breadcrumbs = [],
}: {
    breadcrumbs?: BreadcrumbItemType[];
}) {
    return (
        <>
            <PhoneHeader breadcrumbs={breadcrumbs} />
            <header className="hidden h-16 shrink-0 items-center gap-2 px-4 transition-[width,height] ease-linear group-has-data-[collapsible=icon]/sidebar-wrapper:h-12 md:flex">
                <div className="flex min-w-0 items-center gap-2">
                    <SidebarTrigger className="-ml-1 shrink-0" />
                    <Breadcrumbs breadcrumbs={breadcrumbs} />
                </div>
                <div className="ml-auto min-w-0">
                    <EntitySwitcher />
                </div>
            </header>
        </>
    );
}

/**
 * On a phone the page's own title leads and the menu is in the bottom bar.
 * What is left for the top: the way back from a record or a form, and which
 * company the lists are narrowed to (changed in the menu).
 */
function PhoneHeader({ breadcrumbs }: { breadcrumbs: BreadcrumbItemType[] }) {
    const { t } = useTrans();
    const { currentUrl } = useCurrentUrl();
    const switcher = usePage().props.entitySwitcher as {
        current: number | null;
        entities: { id: number; name: string }[];
    } | null;
    // A tab is beside its neighbours, not inside them.
    const tab = useSectionTabs() !== null;
    const back = tab
        ? undefined
        : breadcrumbs.findLast((b) => pathOf(b.href) !== currentUrl);
    const only = switcher?.entities.find((e) => e.id === switcher.current);

    if (!back && !only) {
        return null;
    }

    return (
        <header className="flex min-h-11 items-center justify-between gap-3 px-4 pt-1 text-sm md:hidden">
            {back && (
                <Link
                    href={back.href}
                    className="-ms-1.5 inline-flex min-h-11 min-w-0 items-center gap-0.5 rounded-md pe-2 font-medium text-primary outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50"
                >
                    <ChevronLeft className="size-5 shrink-0" aria-hidden />
                    <span className="truncate">{t(back.title)}</span>
                </Link>
            )}
            {only && (
                <span className="ms-auto max-w-[50%] truncate rounded-full bg-accent px-2.5 py-0.5 text-xs font-medium text-accent-foreground">
                    {only.name}
                </span>
            )}
        </header>
    );
}
