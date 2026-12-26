import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { formatCount, spread } from '@/lib/whatsapp-campaign';
import type { WhatsAppAudienceCount, WhatsAppCapacity } from '@/types';

/** Who will get it, who was left out, and over how many days. */
export function AudienceSummary({
    counts,
    recipients,
    loading,
    capacity,
    later,
}: {
    counts: WhatsAppAudienceCount | null;
    recipients: number | null;
    loading: boolean;
    capacity: WhatsAppCapacity;
    later: boolean;
}) {
    const { t } = useTranslation();
    const leftOut = counts
        ? [
              { label: t('Blacklisted'), value: counts.blacklisted },
              { label: t('Asked to stop'), value: counts.opted_out },
              { label: t('Duplicates'), value: counts.duplicates },
              { label: t('Invalid numbers'), value: counts.invalid },
          ].filter((row) => row.value > 0)
        : [];
    const plan = recipients ? spread(recipients, capacity, later) : null;

    return (
        <section aria-live="polite" className="space-y-3 text-sm">
            <div className="flex items-baseline justify-between gap-3">
                <h2 className="font-medium">{t('Recipients')}</h2>
                <span className="flex items-center gap-2">
                    {loading && <Spinner className="size-3.5" />}
                    <span
                        className={cn(
                            'text-lg font-semibold tabular-nums transition-opacity',
                            loading && 'opacity-50',
                        )}
                    >
                        {recipients === null ? '–' : formatCount(recipients)}
                    </span>
                </span>
            </div>

            {leftOut.length > 0 && (
                <dl className="space-y-1 text-muted-foreground">
                    {leftOut.map((row) => (
                        <div
                            key={row.label}
                            className="flex justify-between gap-3"
                        >
                            <dt>{row.label}</dt>
                            <dd className="tabular-nums">
                                −{formatCount(row.value)}
                            </dd>
                        </div>
                    ))}
                </dl>
            )}

            {plan && plan.days > 1 && (
                <p className="border-t pt-3 text-pretty">
                    {plan.today > 0
                        ? t(
                              'Spread over :days days: :today the first day, then up to :perDay a day.',
                              {
                                  days: plan.days,
                                  today: formatCount(plan.today),
                                  perDay: formatCount(plan.perDay),
                              },
                          )
                        : t(
                              "Today's limit is used up. It starts tomorrow, up to :perDay a day.",
                              { perDay: formatCount(plan.perDay) },
                          )}
                </p>
            )}
            {capacity.per_day !== null && (
                <p className="text-xs text-pretty text-muted-foreground">
                    {capacity.known
                        ? t(
                              'Meta limits how many people you can write to per day. 10% is kept for order messages.',
                          )
                        : t(
                              'Meta has not told us your daily limit yet, so we count on 250 people a day, with 10% kept for order messages.',
                          )}
                </p>
            )}
        </section>
    );
}
