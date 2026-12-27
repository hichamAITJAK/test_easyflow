import { useState } from 'react';
import { Bar, BarChart, CartesianGrid, XAxis, YAxis } from 'recharts';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { ChartContainer, ChartTooltip } from '@/components/ui/chart';
import type { ChartConfig } from '@/components/ui/chart';
import {
    ChartKey,
    ChartTip,
    MetricToggle,
} from '@/components/whatsapp/usage/chart-parts';
import type { UsageMetric } from '@/components/whatsapp/usage/chart-parts';
import { useTranslation } from '@/hooks/use-translation';
import { formatCount } from '@/lib/whatsapp-campaign';
import {
    categoryColor,
    formatLocal,
    formatUsd,
    priceCategories,
} from '@/lib/whatsapp-usage';
import type { WhatsAppPriceCategory, WhatsAppUsage } from '@/types';

const categories = Object.keys(priceCategories) as WhatsAppPriceCategory[];

/** Each day's messages, or their cost, split the way Meta prices them. */
export function DailyChart({ days }: { days: WhatsAppUsage['days'] }) {
    const { t, locale } = useTranslation();
    const [metric, setMetric] = useState<UsageMetric>('messages');
    const cost = metric === 'cost';
    const format = cost ? formatUsd : formatCount;
    const config = Object.fromEntries(
        categories.map((key) => {
            const { label, light, dark } = priceCategories[key];

            return [key, { label: t(label), theme: { light, dark } }];
        }),
    ) satisfies ChartConfig;
    const data = days.map((day) => ({
        date: day.date,
        ...(cost ? day.cost : day.sent),
    }));
    const empty = data.every((d) => categories.every((c) => d[c] === 0));

    return (
        <Card>
            <CardHeader className="flex flex-wrap items-start justify-between gap-3">
                <div className="space-y-1">
                    <CardTitle>
                        {cost ? t('Cost by day') : t('Messages by day')}
                    </CardTitle>
                    <CardDescription>
                        {t('Split by the category Meta prices')}
                    </CardDescription>
                </div>
                <MetricToggle value={metric} onChange={setMetric} />
            </CardHeader>
            <CardContent>
                <ChartContainer
                    config={config}
                    className="aspect-auto h-64 w-full flex-col"
                >
                    <BarChart
                        accessibilityLayer
                        data={data}
                        margin={{ top: 8, right: 4, left: 0, bottom: 0 }}
                    >
                        <CartesianGrid vertical={false} />
                        <XAxis
                            dataKey="date"
                            tickLine={false}
                            axisLine={false}
                            tickMargin={8}
                            minTickGap={28}
                            tickFormatter={(date: string) =>
                                formatLocal(date, locale, {
                                    day: 'numeric',
                                    month: 'short',
                                })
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
                                const day = payload?.[0]?.payload as
                                    (typeof data)[number] | undefined;

                                return active && day ? (
                                    <ChartTip
                                        title={formatLocal(day.date, locale, {
                                            weekday: 'long',
                                            day: 'numeric',
                                            month: 'long',
                                        })}
                                        items={categories.map((key) => ({
                                            key,
                                            label: t(
                                                priceCategories[key].label,
                                            ),
                                            color: `var(--color-${key})`,
                                            value: format(day[key]),
                                        }))}
                                        total={format(
                                            categories.reduce(
                                                (sum, key) => sum + day[key],
                                                0,
                                            ),
                                        )}
                                    />
                                ) : null;
                            }}
                        />
                        {categories.map((key) => (
                            <Bar
                                key={key}
                                dataKey={key}
                                stackId="day"
                                fill={`var(--color-${key})`}
                                stroke="var(--card)"
                                strokeWidth={1}
                                radius={3}
                                maxBarSize={24}
                                isAnimationActive={false}
                            />
                        ))}
                    </BarChart>
                </ChartContainer>
                <div className="mt-3">
                    <ChartKey
                        items={categories.map((key) => ({
                            key,
                            label: t(priceCategories[key].label),
                            color: categoryColor(key),
                        }))}
                    />
                </div>
            </CardContent>
        </Card>
    );
}
