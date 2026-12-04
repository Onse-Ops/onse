import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { DemoBanner } from '@/components/demo-banner';
import { MissingRateFix } from '@/components/missing-rate-fix';
import { SectionTabs } from '@/components/section-tabs';
import type { AppLayoutProps } from '@/types';

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: AppLayoutProps) {
    return (
        <AppShell variant="sidebar">
            <AppSidebar />
            <AppContent variant="sidebar" className="min-w-0 overflow-x-clip">
                <DemoBanner />
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                <SectionTabs />
                <MissingRateFix />
                {children}
            </AppContent>
        </AppShell>
    );
}
