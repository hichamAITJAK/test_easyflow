import { Head, Link, router } from '@inertiajs/react';
import { Download, Plus, Store } from 'lucide-react';
import { useState } from 'react';
import { PILL_TABS_LIST, PILL_TABS_TRIGGER } from '@/components/pill-tabs';
import { Badge } from '@/components/ui/badge';
import {
    Breadcrumb,
    BreadcrumbItem,
    BreadcrumbLink,
    BreadcrumbList,
    BreadcrumbPage,
    BreadcrumbSeparator,
} from '@/components/ui/breadcrumb';
import { Button } from '@/components/ui/button';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { AutoConfirmationCard } from '@/components/whatsapp/auto-confirmation-card';
import { AutomationsTable } from '@/components/whatsapp/automations-table';
import { LimitMeter } from '@/components/whatsapp/number/limit-meter';
import { NumberAlert } from '@/components/whatsapp/number/number-alerts';
import {
    DefaultBadge,
    NumberStatusBadge,
} from '@/components/whatsapp/number/number-badges';
import { NumberDialogs } from '@/components/whatsapp/number/number-dialogs';
import type { NumberDialog } from '@/components/whatsapp/number/number-dialogs';
import { NumberKpis } from '@/components/whatsapp/number/number-kpis';
import { NumberMenu } from '@/components/whatsapp/number/number-menu';
import { NumberTemplatesCard } from '@/components/whatsapp/number/number-templates-card';
import { TrendCard } from '@/components/whatsapp/number/trend-card';
import { TemplateDialog } from '@/components/whatsapp/template-dialog';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { formatCount } from '@/lib/whatsapp-campaign';
import { qualityOf } from '@/lib/whatsapp-number';
import { formatAgo } from '@/lib/whatsapp-usage';
import { index as numbersIndex } from '@/routes/whatsapp';
import { gallery } from '@/routes/whatsapp/automations';
import { show } from '@/routes/whatsapp/numbers';
import { exportMethod } from '@/routes/whatsapp/usage';
import type {
    WhatsAppAccount,
    WhatsAppAutomation,
    WhatsAppNumber as LinkedNumber,
    WhatsAppNumberPeriod,
    WhatsAppNumberStats,
    WhatsAppTemplate,
    WhatsAppTriggerOption,
} from '@/types';

const periods: Record<WhatsAppNumberPeriod, string> = {
    '24h': '24 hours',
    '7d': '7 days',
    '30d': '30 days',
};

/**
 * One number's page: is it healthy, what it sent and what that cost, the
 * messages it can send and what runs on it.
 */
export default function WhatsAppNumber({
    account,
    filters,
    stats,
    reachedToday,
    storeIds,
    stores,
    templates,
    usedBy,
    variables,
    sample,
    automations,
    agents,
    sources,
    triggers,
    webhookUrl,
}: {
    account: WhatsAppAccount;
    filters: { period: WhatsAppNumberPeriod; automation: number | null };
    stats: WhatsAppNumberStats;
    reachedToday: number;
    storeIds: number[];
    stores: { id: number; name: string }[];
    templates: WhatsAppTemplate[];
    usedBy: Record<string, string[]>;
    variables: string[];
    sample: Record<string, string>;
    automations: WhatsAppAutomation[];
    agents: { id: number; name: string }[];
    sources: { value: string; label: string }[];
    triggers: WhatsAppTriggerOption[];
    webhookUrl: string;
}) {
    const { t, locale } = useTranslation();
    const [dialog, setDialog] = useState<NumberDialog | null>(null);
    const [editing, setEditing] = useState<WhatsAppTemplate | null>(null);
    const quality = qualityOf(account.quality_rating);
    const number: LinkedNumber = {
        ...account,
        stores: stores.filter((store) => storeIds.includes(store.id)),
        approved_templates: templates.filter(
            (tpl) => tpl.status === 'approved',
        ),
        automations: automations.filter((a) => a.is_active).map((a) => a.name),
    };

    const filter = (change: Partial<typeof filters>) => {
        const next = { ...filters, ...change };
        router.get(
            show(account.id, {
                query: {
                    period: next.period,
                    automation: next.automation ?? undefined,
                },
            }).url,
            {},
            {
                only: ['filters', 'stats'],
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    };

    const chip = 'gap-1.5 font-medium text-muted-foreground';

    return (
        <div className="space-y-6 p-4">
            <Head
                title={account.display_phone_number ?? t('WhatsApp number')}
            />

            <header className="space-y-3">
                <Breadcrumb>
                    <BreadcrumbList>
                        <BreadcrumbItem>
                            <BreadcrumbLink asChild>
                                <Link href={numbersIndex()}>
                                    {t('WhatsApp numbers')}
                                </Link>
                            </BreadcrumbLink>
                        </BreadcrumbItem>
                        <BreadcrumbSeparator />
                        <BreadcrumbItem>
                            <BreadcrumbPage className="tabular-nums">
                                {account.display_phone_number}
                            </BreadcrumbPage>
                        </BreadcrumbItem>
                    </BreadcrumbList>
                </Breadcrumb>
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0 space-y-3">
                        <h1 className="flex flex-wrap items-baseline gap-x-3 text-2xl font-semibold tracking-tight">
                            <span className="tabular-nums">
                                {account.display_phone_number}
                            </span>
                            <span className="text-lg font-medium text-muted-foreground">
                                {account.verified_name}
                            </span>
                        </h1>
                        <div className="flex flex-wrap items-center gap-1.5">
                            <NumberStatusBadge status={account.status} />
                            {account.is_default && <DefaultBadge />}
                            <Badge
                                variant="outline"
                                className={cn('gap-1.5', quality.tone)}
                                title={t(quality.hint)}
                            >
                                <span
                                    aria-hidden
                                    className="size-1.5 rounded-full bg-current"
                                />
                                {t('Quality: :quality', {
                                    quality: t(quality.label).toLowerCase(),
                                })}
                            </Badge>
                            <Badge variant="outline" className={chip}>
                                {account.daily_limit !== null ? (
                                    <>
                                        <LimitMeter
                                            used={reachedToday}
                                            limit={account.daily_limit}
                                            label={t('Daily limit used')}
                                            className="w-12"
                                        />
                                        {t(
                                            ':used of :limit customers in 24 hours',
                                            {
                                                used: formatCount(reachedToday),
                                                limit: formatCount(
                                                    account.daily_limit,
                                                ),
                                            },
                                        )}
                                    </>
                                ) : (
                                    t('Customers reached in 24 hours: :count', {
                                        count: formatCount(reachedToday),
                                    })
                                )}
                            </Badge>
                            {number.stores.map((store) => (
                                <Badge
                                    key={store.id}
                                    variant="outline"
                                    className={chip}
                                >
                                    <Store />
                                    {store.name}
                                </Badge>
                            ))}
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Tabs
                            value={filters.period}
                            onValueChange={(period) =>
                                filter({
                                    period: period as WhatsAppNumberPeriod,
                                })
                            }
                        >
                            <TabsList
                                className={PILL_TABS_LIST}
                                aria-label={t('Period')}
                            >
                                {Object.entries(periods).map(
                                    ([value, label]) => (
                                        <TabsTrigger
                                            key={value}
                                            value={value}
                                            className={PILL_TABS_TRIGGER}
                                        >
                                            {t(label)}
                                        </TabsTrigger>
                                    ),
                                )}
                            </TabsList>
                        </Tabs>
                        <Button asChild variant="outline">
                            <a
                                href={
                                    exportMethod({
                                        query: {
                                            number: account.id,
                                            period: filters.period,
                                        },
                                    }).url
                                }
                                download
                            >
                                <Download />
                                {t('Export CSV')}
                            </a>
                        </Button>
                        <Button asChild>
                            <Link
                                href={gallery({
                                    query: { account: account.id },
                                })}
                            >
                                <Plus />
                                {t('New automation')}
                            </Link>
                        </Button>
                        <NumberMenu
                            number={number}
                            onOpen={(kind) => setDialog({ kind, number })}
                        />
                    </div>
                </div>
            </header>

            {account.status !== 'active' && (
                <NumberAlert
                    urgent
                    action={
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setDialog({ kind: 'token', number })}
                        >
                            {t('Replace token')}
                        </Button>
                    }
                >
                    {t(
                        'Meta refused the token, so nothing is sent from this number. Paste a new one: your templates and automations stay.',
                    )}
                </NumberAlert>
            )}

            <NumberKpis automations={automations} stats={stats} />

            <div className="grid gap-6 xl:grid-cols-[minmax(0,1fr)_24rem]">
                <TrendCard
                    bars={stats.bars}
                    period={filters.period}
                    automations={automations}
                    automation={filters.automation}
                    onAutomation={(automation) => filter({ automation })}
                />
                <NumberTemplatesCard
                    account={account}
                    templates={templates}
                    usedBy={usedBy}
                    sample={sample}
                    onTest={(template) =>
                        setDialog({
                            kind: 'test',
                            number,
                            templateId: template.id,
                        })
                    }
                    onEdit={setEditing}
                />
            </div>

            <AutomationsTable
                embedded
                automations={automations}
                templates={templates}
                stores={stores}
                agents={agents}
                sources={sources}
                triggers={triggers}
                account={account}
            />

            <AutoConfirmationCard account={account} templates={templates} />

            <p className="text-xs break-words text-muted-foreground">
                {account.last_synced_at &&
                    t('Checked with Meta :when.', {
                        when: formatAgo(account.last_synced_at, locale),
                    })}{' '}
                {t('Webhook address for Meta: :url', { url: webhookUrl })}
            </p>

            <NumberDialogs
                dialog={dialog}
                onClose={() => setDialog(null)}
                stores={stores}
                sample={sample}
            />
            <TemplateDialog
                open={editing !== null}
                onOpenChange={(open) => !open && setEditing(null)}
                template={editing}
                variables={variables}
                sample={sample}
                accountId={account.id}
            />
        </div>
    );
}
