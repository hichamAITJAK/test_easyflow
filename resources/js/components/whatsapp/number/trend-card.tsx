import { useId, useState } from 'react';
import { Bar, BarChart, XAxis, YAxis } from 'recharts';
import {
    Card,
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { ChartContainer, ChartTooltip } from '@/components/ui/chart';
import type { ChartConfig } from '@/components/ui/chart';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    ChartKey,
    ChartTip,
    MetricToggle,
} from '@/components/whatsapp/usage/chart-parts';
import type { UsageMetric } from '@/components/whatsapp/usage/chart-parts';
import { useTranslation } from '@/hooks/use-translation';
import { formatCount } from '@/lib/whatsapp-campaign';
import { formatLocal, formatUsd } from '@/lib/whatsapp-usage';
import type {
    WhatsAppAutomation,
    WhatsAppNumberPeriod,
    WhatsAppNumberStats,
} from '@/types';

const ALL = 'all';

const series = {
    messages: [
        { key: 'delivered', label: 'Arrived', color: 'var(--chart-1)' },
        {
            key: 'waiting',
            label: 'On the way',
            color: 'var(--muted-foreground)',
        },
        { key: 'failed', label: 'Failed', color: 'var(--destructive)' },
    ],
    cost: [{ key: 'cost', label: 'Estimated cost', color: 'var(--primary)' }],
} as const satisfies Record<
    UsageMetric,
    { key: string; label: string; color: string }[]
>;

const config: ChartConfig = {};

const notes: Record<WhatsAppNumberPeriod, string> = {
    '24h': 'One bar is one hour.',
    '7d': 'One bar is six hours.',
    '30d': 'One bar is one day.',
};

type NumberBar = WhatsAppNumberStats['bars'][number];

/** When the number sends, and what does not arrive. */
export function TrendCard({
    bars,
    period,
    automations,
    automation,
    onAutomation,
}: {
    bars: NumberBar[];
    period: WhatsAppNumberPeriod;
    automations: WhatsAppAutomation[];
    /** Only this one's messages. */
    automation: number | null;
    onAutomation: (id: number | null) => void;
}) {
    const { t, locale } = useTranslation();
    const id = useId().replace(/:/g, '');
    const [metric, setMetric] = useState<UsageMetric>('messages');
    const cost = metric === 'cost';
    const format = cost ? formatUsd : formatCount;
    const shown = series[metric];
    const empty = bars.every((bar) => (cost ? bar.cost : bar.sent) === 0);

    const title = (at: string) =>
        formatLocal(at, locale, {
            weekday: 'long',
            day: 'numeric',
            month: 'long',
            ...(period === '30d' ? {} : { hour: '2-digit', minute: '2-digit' }),
        });

    return (
        <Card className="pb-0">
            <CardHeader className="flex flex-wrap items-start justify-between gap-3">
                <div className="space-y-1">
                    <CardTitle>{t('Message activity')}</CardTitle>
                    <CardDescription>
                        {t('When this number sends, and what arrives')}
                    </CardDescription>
                </div>
                <Select
                    value={String(automation ?? ALL)}
                    onValueChange={(value) =>
                        onAutomation(value === ALL ? null : Number(value))
                    }
                >
                    <SelectTrigger
                        className="w-60 max-sm:w-full"
                        aria-label={t('Automation')}
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value={ALL}>{t('All messages')}</SelectItem>
                        {automations.map((a) => (
                            <SelectItem key={a.id} value={String(a.id)}>
                                {a.name}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </CardHeader>
            <CardContent className="flex flex-1 flex-col gap-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <MetricToggle value={metric} onChange={setMetric} />
                    <ChartKey
                        items={shown.map((s) => ({ ...s, label: t(s.label) }))}
                    />
                </div>
                <div className="relative min-h-64 flex-1 xl:min-h-88">
                    <ChartContainer
                        config={config}
                        className="absolute inset-0 aspect-auto"
                    >
                        <BarChart
                            accessibilityLayer
                            data={bars}
                            barCategoryGap="18%"
                            margin={{ top: 8, right: 4, left: 0, bottom: 0 }}
                        >
                            <defs>
                                {shown.map(({ key, color }) => (
                                    <pattern
                                        key={key}
                                        id={`${id}-${key}`}
                                        width={7}
                                        height={7}
                                        patternUnits="userSpaceOnUse"
                                        patternTransform="rotate(45)"
                                    >
                                        <rect
                                            width={7}
                                            height={7}
                                            style={{ fill: 'var(--card)' }}
                                        />
                                        <rect
                                            width={7}
                                            height={7}
                                            style={{
                                                fill: color,
                                                opacity: 0.3,
                                            }}
                                        />
                                        <rect
                                            width={3.6}
                                            height={7}
                                            style={{ fill: color }}
                                        />
                                    </pattern>
                                ))}
                            </defs>
                            <XAxis
                                dataKey="at"
                                tickLine={false}
                                axisLine={false}
                                tickMargin={8}
                                minTickGap={24}
                                ticks={
                                    period === '7d'
                                        ? bars
                                              .filter((b) =>
                                                  b.at.endsWith('T00:00'),
                                              )
                                              .map((b) => b.at)
                                        : undefined
                                }
                                tickFormatter={(at: string) =>
                                    formatLocal(
                                        at,
                                        locale,
                                        period === '24h'
                                            ? {
                                                  hour: '2-digit',
                                                  minute: '2-digit',
                                              }
                                            : period === '7d'
                                              ? {
                                                    weekday: 'short',
                                                    day: 'numeric',
                                                }
                                              : {
                                                    day: 'numeric',
                                                    month: 'short',
                                                },
                                    )
                                }
                            />
                            <YAxis
                                width={cost ? 56 : 40}
                                tickLine={false}
                                axisLine={false}
                                allowDecimals={cost}
                                domain={[0, empty ? 4 : 'auto']}
                                tickFormatter={format}
                            />
                            <ChartTooltip
                                content={({ active, payload }) => {
                                    const bar = payload?.[0]?.payload as
                                        NumberBar | undefined;

                                    return active && bar ? (
                                        <ChartTip
                                            title={title(bar.at)}
                                            items={shown.map((s) => ({
                                                ...s,
                                                label: t(s.label),
                                                value: format(bar[s.key]),
                                            }))}
                                            total={
                                                cost
                                                    ? undefined
                                                    : format(bar.sent)
                                            }
                                        />
                                    ) : null;
                                }}
                            />
                            {shown.map(({ key }, i) => (
                                <Bar
                                    key={key}
                                    dataKey={key}
                                    stackId="slot"
                                    fill={`url(#${id}-${key})`}
                                    stroke="var(--card)"
                                    strokeWidth={1}
                                    radius={4}
                                    maxBarSize={24}
                                    background={
                                        i === 0
                                            ? {
                                                  fill: 'var(--muted)',
                                                  radius: 4,
                                              }
                                            : false
                                    }
                                    isAnimationActive={false}
                                />
                            ))}
                        </BarChart>
                    </ChartContainer>
                    {empty && (
                        <p className="pointer-events-none absolute inset-0 flex items-center justify-center pb-8 text-muted-foreground">
                            <span className="rounded-md bg-card px-3 py-1.5">
                                {t('Nothing sent in this period')}
                            </span>
                        </p>
                    )}
                </div>
            </CardContent>
            <CardFooter className="text-xs text-muted-foreground">
                {t(notes[period])}
            </CardFooter>
        </Card>
    );
}
