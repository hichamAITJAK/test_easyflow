import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Progress } from '@/components/ui/progress';
import { useTranslation } from '@/hooks/use-translation';
import { formatCount } from '@/lib/whatsapp-campaign';
import type { WhatsAppCampaign } from '@/types';

const share = (part: number, whole: number) =>
    whole === 0 ? 0 : Math.round((part / whole) * 100);

/**
 * From sent to answered, each step against the messages sent, and beside
 * it the taps per button and whoever fell out on the way.
 */
export function CampaignResults({
    campaign,
    clicks,
}: {
    campaign: WhatsAppCampaign;
    clicks: { text: string; count: number }[];
}) {
    const { t } = useTranslation();
    const { funnel } = campaign;
    const stages = [
        { label: t('Sent'), value: funnel.sent },
        { label: t('Reached the phone'), value: funnel.delivered },
        { label: t('Read'), value: funnel.read },
        { label: t('Replied'), value: funnel.replied },
    ];
    const rest = [
        { label: t('Waiting'), value: funnel.pending },
        { label: t('Failed'), value: funnel.failed },
        { label: t('Asked to stop'), value: funnel.opted_out },
        { label: t('Skipped'), value: funnel.skipped },
    ].filter((row) => row.value > 0 || row.label !== t('Skipped'));

    return (
        <Card>
            <CardHeader>
                <CardTitle>{t('Results')}</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-x-12 gap-y-8 md:grid-cols-[1.6fr_1fr]">
                <dl className="space-y-4">
                    {stages.map((stage) => {
                        const percent = share(stage.value, funnel.sent);

                        return (
                            <div
                                key={stage.label}
                                className="grid grid-cols-[8.5rem_1fr_5.5rem] items-center gap-3 text-sm"
                            >
                                <dt>{stage.label}</dt>
                                <dd className="contents">
                                    <Progress
                                        value={percent}
                                        className="h-2.5"
                                        aria-label={stage.label}
                                    />
                                    <span className="text-right tabular-nums">
                                        <span className="font-semibold">
                                            {formatCount(stage.value)}
                                        </span>{' '}
                                        <span className="text-muted-foreground">
                                            {percent}%
                                        </span>
                                    </span>
                                </dd>
                            </div>
                        );
                    })}
                </dl>

                <div className="space-y-6 text-sm">
                    {clicks.length > 0 && (
                        <section>
                            <h3 className="mb-2 font-medium">
                                {t('Buttons tapped')}
                            </h3>
                            <Rows
                                rows={clicks.map((click) => ({
                                    label: click.text,
                                    value: click.count,
                                }))}
                            />
                        </section>
                    )}
                    <section>
                        <h3 className="mb-2 font-medium">{t('The others')}</h3>
                        <Rows rows={rest} />
                    </section>
                </div>
            </CardContent>
        </Card>
    );
}

function Rows({ rows }: { rows: { label: string; value: number }[] }) {
    return (
        <dl className="space-y-1.5">
            {rows.map((row) => (
                <div key={row.label} className="flex justify-between gap-4">
                    <dt className="truncate text-muted-foreground">
                        {row.label}
                    </dt>
                    <dd className="tabular-nums">{formatCount(row.value)}</dd>
                </div>
            ))}
        </dl>
    );
}
