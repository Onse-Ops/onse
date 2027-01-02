import { Link } from '@inertiajs/react';
import type { MouseEvent } from 'react';
import AppLogo from '@/components/app-logo';
import { NavMain } from '@/components/nav-main';
import { EntitySwitcher } from '@/components/entity-switcher';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useNavigation } from '@/hooks/use-navigation';
import { dashboard } from '@/routes';

export function AppSidebar() {
    const { setOpenMobile } = useSidebar();
    const nav = useNavigation();

    // On a phone the menu lies over the page: any choice in it closes it, also
    // of the page already open. Includes the account menu (React bubbles there).
    const close = () => setOpenMobile(false);
    const closeOnLink = (e: MouseEvent) => {
        if ((e.target as Element).closest('a')) {
            close();
        }
    };

    return (
        <Sidebar collapsible="icon" variant="sidebar">
            <SidebarHeader onClick={closeOnLink}>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={dashboard()} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
                <div className="px-1 md:hidden">
                    <EntitySwitcher className="w-full" onSwitched={close} />
                </div>
            </SidebarHeader>

            <SidebarContent onClick={closeOnLink}>
                <NavMain groups={nav.main} />
            </SidebarContent>

            <SidebarFooter onClick={closeOnLink}>
                {nav.footer.length > 0 && (
                    <NavMain groups={[{ label: null, sections: nav.footer }]} />
                )}
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
