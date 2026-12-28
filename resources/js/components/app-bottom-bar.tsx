import { Link, usePage } from '@inertiajs/react';
import { Menu } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useSidebar } from '@/components/ui/sidebar';
import { getVisibleNavItems } from '@/config/nav-items';
import { useActiveNavItem } from '@/hooks/use-active-nav-item';
import { useNavCounts } from '@/hooks/use-nav-counts';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import type { PageProps } from '@/types';

/** The pages opened all day, by nav title, with a label that fits. */
const TABS: Record<string, string> = {
    Dashboard: 'Home',
    Orders: 'Orders',
    Parcels: 'Parcels',
    Messages: 'Messages',
};

const TAB_CLASS =
    'group flex min-w-0 flex-1 flex-col items-center justify-center gap-1 outline-none';

/**
 * The admin's menu on a phone: the main pages within thumb reach, and
 * "More" for the full menu. Its height is --bottom-bar, set by the
 * layout, which keeps the same room under every page.
 */
export function AppBottomBar() {
    const { t } = useTranslation();
    const { auth } = usePage<PageProps>().props;
    const { isMobile, openMobile, setOpenMobile } = useSidebar();

    const items = getVisibleNavItems(auth.user?.role);
    const isActive = useActiveNavItem(items);
    const tabs = items.filter((item) => item.title in TABS);

    // The full menu keeps the count on desktop; here it is closed.
    const countOf = useNavCounts(items, isMobile);
    // What waits behind "More": the pages without a tab of their own.
    const behindMore = items
        .filter((item) => !tabs.includes(item))
        .reduce((sum, item) => sum + countOf(item), 0);

    return (
        <nav
            // Full-height pages (Messages) stop above this bar.
            data-bottom-bar
            aria-label={t('Main menu')}
            className="fixed inset-x-0 bottom-0 z-40 flex h-(--bottom-bar) border-t bg-background pb-[env(safe-area-inset-bottom)] md:hidden print:hidden"
        >
            {tabs.map((item) => {
                const active = isActive(item);

                return (
                    <Link
                        key={item.title}
                        href={item.href}
                        prefetch
                        aria-current={active ? 'page' : undefined}
                        className={TAB_CLASS}
                    >
                        {item.icon && (
                            <TabIcon
                                icon={item.icon}
                                active={active}
                                count={countOf(item)}
                            />
                        )}
                        <TabLabel active={active}>
                            {t(TABS[item.title])}
                        </TabLabel>
                    </Link>
                );
            })}
            <button
                type="button"
                aria-haspopup="dialog"
                aria-expanded={openMobile}
                onClick={() => setOpenMobile(true)}
                className={TAB_CLASS}
            >
                {/* Lit when the current page is only in the full menu. */}
                <TabIcon
                    icon={Menu}
                    active={!tabs.some(isActive)}
                    count={behindMore}
                />
                <TabLabel active={!tabs.some(isActive)}>{t('More')}</TabLabel>
            </button>
        </nav>
    );
}

function TabIcon({
    icon: Icon,
    active,
    count = 0,
}: {
    icon: LucideIcon;
    active: boolean;
    count?: number;
}) {
    const { t } = useTranslation();

    return (
        <span
            className={cn(
                'relative flex h-7 w-12 items-center justify-center rounded-full transition-colors duration-150 group-focus-visible:ring-3 group-focus-visible:ring-ring/50',
                active
                    ? 'bg-primary text-primary-foreground'
                    : 'text-muted-foreground group-active:bg-muted',
            )}
        >
            <Icon className="size-5" aria-hidden />
            {count > 0 && (
                <span className="absolute -top-0.5 left-7 flex h-4 min-w-4 items-center justify-center rounded-full bg-[#F2602F] px-1 text-[10px] leading-none font-bold text-white tabular-nums ring-2 ring-background">
                    {count > 99 ? '99+' : count}
                    <span className="sr-only"> {t('unread messages')}</span>
                </span>
            )}
        </span>
    );
}

function TabLabel({ active, children }: { active: boolean; children: string }) {
    return (
        <span
            className={cn(
                'max-w-full truncate text-[10px] leading-tight',
                active
                    ? 'font-semibold text-foreground'
                    : 'font-medium text-muted-foreground',
            )}
        >
            {children}
        </span>
    );
}
