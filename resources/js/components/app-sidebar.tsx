import { Link, usePage } from '@inertiajs/react';
import AppLogo from '@/components/app-logo';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useTrans } from '@/hooks/use-trans';
import { buildNavigation, type InboxCounts } from '@/lib/navigation';
import { dashboard } from '@/routes';

export function AppSidebar() {
    const { t } = useTrans();
    const { auth, modules, inboxCount, inboxCounts, timeOffCount } = usePage<{
        inboxCount?: number;
        inboxCounts?: InboxCounts;
        timeOffCount?: number;
    }>().props;
    const nav = buildNavigation(
        t,
        auth.can,
        inboxCount ?? 0,
        timeOffCount ?? 0,
        inboxCounts,
        modules,
    );

    return (
        <Sidebar collapsible="icon" variant="sidebar">
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboard()} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain groups={nav.main} />
            </SidebarContent>

            <SidebarFooter>
                {nav.footer.length > 0 && (
                    <NavMain groups={[{ label: null, sections: nav.footer }]} />
                )}
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
