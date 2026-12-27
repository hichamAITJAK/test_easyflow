import { AppBottomBar } from '@/components/app-bottom-bar';
import { AppContent } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import type { AppLayoutProps } from '@/types';

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
}: AppLayoutProps) {
    return (
        <AppShell
            variant="sidebar"
            className="max-md:[--bottom-bar:calc(3.75rem+env(safe-area-inset-bottom))]"
        >
            <AppSidebar />
            <AppContent
                variant="sidebar"
                className="overflow-x-hidden max-md:pb-(--bottom-bar)"
            >
                <AppSidebarHeader breadcrumbs={breadcrumbs} />
                {children}
            </AppContent>
            <AppBottomBar />
        </AppShell>
    );
}
