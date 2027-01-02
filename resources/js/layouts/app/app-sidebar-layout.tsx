import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { DemoBanner } from '@/components/demo-banner';
import { MissingRateFix } from '@/components/missing-rate-fix';
import { PhoneBar } from '@/components/phone-bar';
import { SectionTabs } from '@/components/section-tabs';
import { useOfflineMessage } from '@/hooks/use-offline-message';
import { onSignedOutElsewhere, registerWorker } from '@/lib/install';
import type { AppLayoutProps } from '@/types';

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: AppLayoutProps) {
    const { locale } = usePage().props;
    useEffect(() => registerWorker(locale), [locale]);
    useOfflineMessage();
    useEffect(
        () =>
            onSignedOutElsewhere(() => {
                router.clearHistory();
                window.location.reload();
            }),
        [],
    );

    return (
        <AppShell variant="sidebar">
            <AppSidebar />
            <AppContent
                variant="sidebar"
                className="min-w-0 overflow-x-clip max-md:pb-(--phone-bar)"
            >
                <DemoBanner />
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                <SectionTabs />
                <MissingRateFix />
                {children}
            </AppContent>
            <PhoneBar />
        </AppShell>
    );
}
