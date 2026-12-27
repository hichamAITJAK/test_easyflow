import type { ReactNode } from 'react';
import { Card } from '@/components/ui/card';
import {
    CostDrawing,
    FlowDrawing,
    GaugeDrawing,
    SourcesDrawing,
} from '@/components/whatsapp/number/kpi-drawings';
import { Change } from '@/components/whatsapp/usage/chart-parts';
import { useTranslation } from '@/hooks/use-translation';
import { formatCount } from '@/lib/whatsapp-campaign';
import {
    formatChange,
    formatPercent,
    formatUsd,
    share,
    signed,
} from '@/lib/whatsapp-usage';
import type { WhatsAppAutomation, WhatsAppNumberStats } from '@/types';

function Figure({
    label,
    value,
    drawing,
    children,
}: {
    label: string;
    value: string;
    drawing: ReactNode;
    children: ReactNode;
}) {
    return (
        <Card className="min-h-40 flex-row items-center justify-between gap-2 px-4">
            <div className="flex min-w-0 flex-1 flex-col self-stretch">
                <p className="text-muted-foreground">{label}</p>
                <p className="mt-2 text-2xl font-semibold tracking-tight tabular-nums">
                    {value}
                </p>
                <p className="mt-auto pt-3 text-xs text-muted-foreground">
                    {children}
                </p>
            </div>
            <div className="shrink-0">{drawing}</div>
        </Card>
    );
}

/** What runs on the number, what it sent, how much arrived, what it cost. */
export function NumberKpis({
    automations,
    stats: { totals: now, previous: before },
}: {
    automations: WhatsAppAutomation[];
    stats: WhatsAppNumberStats;
}) {
    const { t } = useTranslation();
    const active = automations.filter((a) => a.is_active).length;
    const rate = share(now.delivered, now.sent);

    return (
        <div className="grid gap-4 md:grid-cols-2 2xl:grid-cols-4">
            <Figure
                label={t('Automations')}
                value={formatCount(automations.length)}
                drawing={<FlowDrawing />}
            >
                {t(':active active, :off off', {
                    active,
                    off: automations.length - active,
                })}
            </Figure>
            <Figure
                label={t('Messages sent')}
                value={formatCount(now.sent)}
                drawing={<SourcesDrawing />}
            >
                {before.sent > 0 ? (
                    <>
                        <Change value={formatChange(now.sent, before.sent)} />{' '}
                        {t('against :count the period before', {
                            count: formatCount(before.sent),
                        })}
                    </>
                ) : (
                    t('Nothing sent the period before')
                )}
            </Figure>
            <Figure
                label={t('Delivery rate')}
                value={now.sent > 0 ? formatPercent(rate, 1) : '–'}
                drawing={
                    <GaugeDrawing
                        rate={rate}
                        value={formatCount(now.delivered)}
                        label={t('arrived')}
                    />
                }
            >
                {now.sent > 0 && before.sent > 0 && (
                    <>
                        <Change
                            value={signed(
                                (rate - share(before.delivered, before.sent)) *
                                    100,
                                ' pts',
                            )}
                        />
                        {' · '}
                    </>
                )}
                {t('Failed: :count', { count: formatCount(now.failed) })}
            </Figure>
            <Figure
                label={t('Estimated cost')}
                value={formatUsd(now.cost)}
                drawing={<CostDrawing />}
            >
                {t('Paid: :paid · Free: :free', {
                    paid: formatCount(now.paid),
                    free: formatCount(now.free),
                })}
            </Figure>
        </div>
    );
}
