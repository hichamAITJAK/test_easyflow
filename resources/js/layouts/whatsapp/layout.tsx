import { Link, router } from '@inertiajs/react';
import type { PropsWithChildren, ReactNode } from 'react';
import Heading from '@/components/heading';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { useTranslation } from '@/hooks/use-translation';
import { cn, toUrl } from '@/lib/utils';
import { index as inboxIndex } from '@/routes/inbox';
import { index as numbersIndex } from '@/routes/whatsapp';
import { index as automationsIndex } from '@/routes/whatsapp/automations';
import { index as campaignsIndex } from '@/routes/whatsapp/campaigns';
import { index as requestsIndex } from '@/routes/whatsapp/requests';
import { index as templatesIndex } from '@/routes/whatsapp/templates';
import { index as usageIndex } from '@/routes/whatsapp/usage';
import type { NavItem, WhatsAppAccount, WhatsAppAccountSummary } from '@/types';

const tabs: (NavItem & { needsNumber?: boolean })[] = [
    { title: 'Numbers', href: numbersIndex() },
    { title: 'Templates', href: templatesIndex(), needsNumber: true },
    { title: 'Automations', href: automationsIndex(), needsNumber: true },
    // Its own page in the main menu: agents use it, not this section.
    { title: 'Inbox', href: inboxIndex(), needsNumber: true },
    { title: 'Requests', href: requestsIndex(), needsNumber: true },
    { title: 'Campaigns', href: campaignsIndex(), needsNumber: true },
    { title: 'Usage', href: usageIndex(), needsNumber: true },
];

/**
 * The WhatsApp section's frame: one heading, one row of tabs, the
 * page below. Tabs that need a linked number stay visible but inert
 * until there is one, so the setup order reads from the nav itself.
 */
export default function WhatsAppLayout({
    account,
    accounts = [],
    actions,
    switcher = true,
    children,
}: PropsWithChildren<{
    account: WhatsAppAccount | null;
    /** Every linked number, for the switcher shown once there are two. */
    accounts?: WhatsAppAccountSummary[];
    /** The page's own primary action, top right. */
    actions?: ReactNode;
    /** Off on a page that filters by number itself. */
    switcher?: boolean;
}>) {
    const { t } = useTranslation();
    const { isCurrentOrParentUrl } = useCurrentUrl();

    // Switching numbers keeps the current tab: only ?account= changes.
    const switchTo = (id: string) => {
        if (typeof window === 'undefined') {
            return;
        }

        const url = new URL(window.location.href);
        url.searchParams.set('account', id);
        router.get(url.pathname + url.search, {}, { preserveScroll: true });
    };

    // Numbers sits at the section root, so a prefix match would light it up
    // everywhere: it owns whatever no other tab claims (link, manage).
    const onNumbersTab = !tabs
        .slice(1)
        .some((tab) => isCurrentOrParentUrl(tab.href));

    const showsNumber = switcher && !onNumbersTab;

    const isActive = (href: NavItem['href']) =>
        toUrl(href) === toUrl(numbersIndex())
            ? onNumbersTab
            : isCurrentOrParentUrl(href);

    return (
        <div className="space-y-6 p-4">
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="min-w-0 flex-1 basis-72">
                    <Heading
                        title={t('WhatsApp')}
                        description={t(
                            'Confirm orders and keep customers posted from your own WhatsApp Business number.',
                        )}
                        className="mb-0"
                    />
                </div>
                <div className="flex items-center gap-3">
                    {actions}
                    {account && accounts.length > 1 && showsNumber ? (
                        <Select
                            value={String(account.id)}
                            onValueChange={switchTo}
                        >
                            <SelectTrigger
                                className="w-64"
                                aria-label={t('Number')}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {accounts.map((a) => (
                                    <SelectItem key={a.id} value={String(a.id)}>
                                        <span className="tabular-nums">
                                            {a.display_phone_number}
                                        </span>
                                        {a.verified_name && (
                                            <span className="text-muted-foreground">
                                                {' '}
                                                · {a.verified_name}
                                            </span>
                                        )}
                                        {a.is_default && (
                                            <span className="text-muted-foreground">
                                                {' '}
                                                ({t('default')})
                                            </span>
                                        )}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    ) : (
                        account?.display_phone_number &&
                        showsNumber && (
                            <div className="text-right text-sm">
                                <p className="font-medium tabular-nums">
                                    {account.display_phone_number}
                                </p>
                                <p className="text-muted-foreground">
                                    {account.verified_name}
                                </p>
                            </div>
                        )
                    )}
                </div>
            </div>

            <nav
                aria-label={t('WhatsApp')}
                className="flex gap-1 overflow-x-auto border-b"
            >
                {tabs.map((tab) => {
                    const active = isActive(tab.href);
                    const disabled = tab.needsNumber && !account;

                    return (
                        <Link
                            key={toUrl(tab.href)}
                            href={tab.href}
                            aria-current={active ? 'page' : undefined}
                            aria-disabled={disabled || undefined}
                            tabIndex={disabled ? -1 : undefined}
                            className={cn(
                                'flex shrink-0 items-center gap-2 border-b-2 px-3 py-2.5 text-sm font-medium transition-colors',
                                active
                                    ? 'border-primary text-foreground'
                                    : 'border-transparent text-muted-foreground hover:border-border hover:text-foreground',
                                disabled && 'pointer-events-none opacity-50',
                            )}
                        >
                            {t(tab.title)}
                        </Link>
                    );
                })}
            </nav>

            <div className="space-y-6">{children}</div>
        </div>
    );
}
