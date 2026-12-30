import { Link } from '@inertiajs/react';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuBadge,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { locate, sectionHref, type NavSectionGroup } from '@/lib/navigation';

/** One entry per section; it opens the section's first screen. */
export function NavMain({ groups }: { groups: NavSectionGroup[] }) {
    const { currentUrl } = useCurrentUrl();
    const current = locate(
        groups.flatMap((g) => g.sections),
        currentUrl,
    );

    return (
        <>
            {groups.map((group, i) => (
                <SidebarGroup
                    key={group.label ?? `group-${i}`}
                    className="px-2 py-0"
                >
                    {group.label && (
                        <SidebarGroupLabel>{group.label}</SidebarGroupLabel>
                    )}
                    <SidebarMenu>
                        {group.sections.map((section) => {
                            const active = current?.section.key === section.key;

                            return (
                                <SidebarMenuItem key={section.key}>
                                    <SidebarMenuButton
                                        asChild
                                        isActive={active}
                                        tooltip={{ children: section.title }}
                                    >
                                        <Link
                                            href={sectionHref(section)}
                                            prefetch
                                            aria-current={
                                                active ? 'page' : undefined
                                            }
                                        >
                                            <section.icon />
                                            <span>{section.title}</span>
                                        </Link>
                                    </SidebarMenuButton>
                                    {!!section.badge && section.badge > 0 && (
                                        <SidebarMenuBadge
                                            aria-label={`${section.badge}`}
                                        >
                                            {section.badge > 99
                                                ? '99+'
                                                : section.badge}
                                        </SidebarMenuBadge>
                                    )}
                                </SidebarMenuItem>
                            );
                        })}
                    </SidebarMenu>
                </SidebarGroup>
            ))}
        </>
    );
}
