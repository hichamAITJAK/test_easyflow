import { Gauge } from 'lucide-react';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { useTranslation } from '@/hooks/use-translation';
import type { WhatsAppUsage } from '@/types';

/**
 * The informational counter (PRD 13.1): what went out this month and
 * what Meta will roughly charge. No wallet, no billing: just numbers so
 * the Meta invoice is no surprise.
 */
export function UsageCard({ usage }: { usage: WhatsAppUsage }) {
    const { t } = useTranslation();
    const deliveryRate =
        usage.sent > 0
            ? Math.round((usage.delivered / usage.sent) * 100)
            : null;
    const month = new Date(`${usage.month}-01T00:00:00`).toLocaleDateString(
        'en-US',
        {
            month: 'long',
            year: 'numeric',
        },
    );

    const rows: { label: string; value: string; hint?: string }[] = [
        {
            label: t('Messages sent'),
            value: usage.sent.toLocaleString('en-US'),
        },
        {
            label: t('Delivered'),
            value: usage.delivered.toLocaleString('en-US'),
            hint: deliveryRate !== null ? `${deliveryRate}%` : undefined,
        },
        {
            label: t('Replies received'),
            value: usage.received.toLocaleString('en-US'),
        },
        { label: t('Failed'), value: usage.failed.toLocaleString('en-US') },
    ];

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <Gauge className="size-5 text-muted-foreground" />
                    {t('Usage in :month', { month })}
                </CardTitle>
                <CardDescription>
                    {t(
                        'Meta bills your card directly for each 24-hour conversation a template opens. This is an estimate, not an invoice.',
                    )}
                </CardDescription>
            </CardHeader>
            <CardContent className="grid gap-6 sm:grid-cols-[1fr_auto]">
                <dl className="grid grid-cols-2 gap-x-8 gap-y-4 text-sm">
                    {rows.map((row) => (
                        <div key={row.label}>
                            <dt className="text-muted-foreground">
                                {row.label}
                            </dt>
                            <dd className="mt-0.5 text-lg font-semibold tabular-nums">
                                {row.value}
                                {row.hint && (
                                    <span className="ml-1.5 text-sm font-normal text-muted-foreground">
                                        {row.hint}
                                    </span>
                                )}
                            </dd>
                        </div>
                    ))}
                </dl>
                <div className="rounded-lg border bg-muted/30 p-4 text-sm sm:min-w-56">
                    <p className="text-muted-foreground">
                        {t('Estimated Meta cost')}
                    </p>
                    <p className="mt-0.5 text-2xl font-semibold tabular-nums">
                        ${usage.estimated_cost_usd.toFixed(2)}
                    </p>
                    <p className="mt-1 text-xs text-muted-foreground">
                        {t(':count conversations × $:price', {
                            count: usage.conversations.toLocaleString('en-US'),
                            price: usage.cost_per_conversation_usd.toFixed(2),
                        })}
                    </p>
                </div>
            </CardContent>
        </Card>
    );
}
