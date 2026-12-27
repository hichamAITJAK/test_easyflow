import { Head, router } from '@inertiajs/react';
import { Download } from 'lucide-react';
import { PILL_TABS_LIST, PILL_TABS_TRIGGER } from '@/components/pill-tabs';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { BudgetCard } from '@/components/whatsapp/usage/budget-card';
import { DailyChart } from '@/components/whatsapp/usage/daily-chart';
import { UsageKpis } from '@/components/whatsapp/usage/usage-kpis';
import {
    CategoriesTable,
    NumbersTable,
    TemplatesTable,
} from '@/components/whatsapp/usage/usage-tables';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import { formatLocal, formatUsd } from '@/lib/whatsapp-usage';
import { exportMethod, index as usageIndex } from '@/routes/whatsapp/usage';
import type {
    WhatsAppAccount,
    WhatsAppAccountSummary,
    WhatsAppBudget,
    WhatsAppPriceCategory,
    WhatsAppUsage,
    WhatsAppUsageFilters,
    WhatsAppUsagePeriod,
} from '@/types';

const periods: Record<WhatsAppUsagePeriod, string> = {
    '7d': '7 days',
    '30d': '30 days',
    month: 'This month',
    last_month: 'Last month',
};

const ALL = 'all';

/** What was sent, what came of it, and what Meta will bill (UC-W7). */
export default function WhatsAppUsagePage({
    account,
    accounts,
    stores,
    filters,
    usage,
    budget,
    rates,
}: {
    account: WhatsAppAccount | null;
    accounts: WhatsAppAccountSummary[];
    stores: { id: number; name: string }[];
    filters: WhatsAppUsageFilters;
    usage: WhatsAppUsage;
    budget: WhatsAppBudget;
    rates: Record<WhatsAppPriceCategory, number>;
}) {
    const { t, locale } = useTranslation();
    const query = (next: WhatsAppUsageFilters) => ({
        query: {
            period: next.period,
            number: next.number ?? undefined,
            store: next.store ?? undefined,
        },
    });
    const show = (change: Partial<WhatsAppUsageFilters>) =>
        router.get(
            usageIndex(query({ ...filters, ...change })).url,
            {},
            {
                only: ['filters', 'usage'],
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    const pick = (value: string) => (value === ALL ? null : Number(value));
    const date = (value: string) =>
        formatLocal(value, locale, { day: 'numeric', month: 'short' });

    return (
        <WhatsAppLayout
            account={account}
            accounts={accounts}
            switcher={false}
            actions={
                <Button asChild variant="outline">
                    <a href={exportMethod(query(filters)).url} download>
                        <Download />
                        {t('Export CSV')}
                    </a>
                </Button>
            }
        >
            <Head title={t('WhatsApp usage')} />
            <h1 className="sr-only">{t('WhatsApp usage')}</h1>

            <div className="flex flex-wrap items-center gap-2">
                <Tabs
                    value={filters.period}
                    onValueChange={(period) =>
                        show({ period: period as WhatsAppUsagePeriod })
                    }
                    className="max-w-full"
                >
                    <TabsList
                        className={PILL_TABS_LIST}
                        aria-label={t('Period')}
                    >
                        {Object.entries(periods).map(([value, label]) => (
                            <TabsTrigger
                                key={value}
                                value={value}
                                className={PILL_TABS_TRIGGER}
                            >
                                {t(label)}
                            </TabsTrigger>
                        ))}
                    </TabsList>
                </Tabs>
                {accounts.length > 1 && (
                    <Select
                        value={String(filters.number ?? ALL)}
                        onValueChange={(value) => show({ number: pick(value) })}
                    >
                        <SelectTrigger
                            className="w-56 max-sm:w-full"
                            aria-label={t('Number')}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>
                                {t('All numbers')}
                            </SelectItem>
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
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                )}
                {stores.length > 1 && (
                    <Select
                        value={String(filters.store ?? ALL)}
                        onValueChange={(value) => show({ store: pick(value) })}
                    >
                        <SelectTrigger
                            className="w-48 max-sm:w-full"
                            aria-label={t('Store')}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>
                                {t('All stores')}
                            </SelectItem>
                            {stores.map((store) => (
                                <SelectItem
                                    key={store.id}
                                    value={String(store.id)}
                                >
                                    {store.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                )}
                <p className="text-sm text-muted-foreground sm:ml-auto">
                    {date(usage.range.from)} – {date(usage.range.to)}
                </p>
            </div>

            <UsageKpis usage={usage} />

            <div className="grid items-stretch gap-6 xl:grid-cols-[minmax(0,1fr)_22rem]">
                <DailyChart days={usage.days} />
                <BudgetCard key={budget.limit} budget={budget} />
            </div>

            <div className="grid items-start gap-6 2xl:grid-cols-2">
                <CategoriesTable usage={usage} />
                <NumbersTable usage={usage} />
            </div>
            <TemplatesTable
                templates={usage.templates}
                phones={Object.fromEntries(
                    accounts.map((a) => [a.id, a.display_phone_number]),
                )}
            />

            <p className="max-w-prose text-xs text-muted-foreground">
                {t(
                    'Costs are estimates at the prices for Morocco: utility :utility, marketing :marketing, bot answers :service after 1,000 free ones per number each month. Your Meta invoice is the final amount.',
                    {
                        utility: formatUsd(rates.utility),
                        marketing: formatUsd(rates.marketing),
                        service: formatUsd(rates.service),
                    },
                )}
            </p>
        </WhatsAppLayout>
    );
}
