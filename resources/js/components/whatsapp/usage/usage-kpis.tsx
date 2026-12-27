import { Card } from '@/components/ui/card';
import { Change } from '@/components/whatsapp/usage/chart-parts';
import { useTranslation } from '@/hooks/use-translation';
import { formatCount } from '@/lib/whatsapp-campaign';
import {
    formatChange,
    formatPercent,
    formatUsd,
    share,
} from '@/lib/whatsapp-usage';
import type { WhatsAppUsage } from '@/types';

/** From sent to confirmed, then what it cost. */
export function UsageKpis({ usage }: { usage: WhatsAppUsage }) {
    const { t } = useTranslation();
    const { totals: now, previous: before } = usage;

    const figures = [
        {
            key: 'sent' as const,
            label: t('Messages sent'),
            hint: t('Compared with the period before'),
        },
        {
            key: 'delivered' as const,
            label: t('Messages delivered'),
            hint: t(':share of sent', {
                share: formatPercent(share(now.delivered, now.sent)),
            }),
        },
        {
            key: 'read' as const,
            label: t('Messages read'),
            hint: t(':share of delivered', {
                share: formatPercent(share(now.read, now.delivered)),
            }),
        },
        {
            key: 'replied' as const,
            label: t('Button replies'),
            hint: t(':share of delivered', {
                share: formatPercent(share(now.replied, now.delivered)),
            }),
        },
        {
            key: 'confirmed' as const,
            label: t('Confirmed on WhatsApp'),
            hint: t('Orders confirmed without a call'),
        },
        {
            key: 'cost' as const,
            label: t('Estimated cost'),
            hint: t('Not billed by Meta: :count', {
                count: formatCount(now.free),
            }),
        },
    ];

    return (
        <Card className="py-0">
            <dl className="grid grid-cols-2 gap-px bg-border lg:grid-cols-3 2xl:grid-cols-6">
                {figures.map(({ key, label, hint }) => (
                    <div
                        key={key}
                        className="min-w-0 space-y-1 bg-card px-4 py-3.5 text-xs text-muted-foreground"
                    >
                        <dt>{label}</dt>
                        <dd className="flex flex-wrap items-baseline gap-x-2">
                            <span className="text-xl font-semibold text-foreground tabular-nums">
                                {key === 'cost'
                                    ? formatUsd(now.cost)
                                    : formatCount(now[key])}
                            </span>
                            <Change
                                value={formatChange(now[key], before[key])}
                                lowerIsBetter={key === 'cost' ? null : false}
                            />
                        </dd>
                        <dd>{hint}</dd>
                    </div>
                ))}
            </dl>
        </Card>
    );
}
