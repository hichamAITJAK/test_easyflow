import { Link } from '@inertiajs/react';
import { TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import { Alert } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { NEAR_LIMIT, qualityOf } from '@/lib/whatsapp-number';
import { formatPercent } from '@/lib/whatsapp-usage';
import { index as templatesIndex } from '@/routes/whatsapp/templates';
import type { WhatsAppNumberRow } from '@/types';

export function NumberAlert({
    urgent = false,
    action,
    children,
}: {
    urgent?: boolean;
    action?: ReactNode;
    children: ReactNode;
}) {
    return (
        <Alert
            role={urgent ? 'alert' : 'status'}
            className={cn(
                'flex flex-wrap items-center gap-x-3 gap-y-2 px-3.5',
                urgent
                    ? 'border-destructive/25 bg-destructive/8'
                    : 'border-warning/40 bg-warning/12',
            )}
        >
            <TriangleAlert
                aria-hidden
                className={cn(
                    'mt-0.5 size-4 shrink-0 translate-y-0! self-start sm:mt-0 sm:self-center',
                    urgent ? 'text-destructive-text!' : 'text-warning-text!',
                )}
            />
            <p className="min-w-0 flex-1 basis-56 text-foreground">
                {children}
            </p>
            {action}
        </Alert>
    );
}

/** What needs a look on any number, the blocking things first. */
export function NumberAlerts({
    numbers,
    onReplaceToken,
}: {
    numbers: WhatsAppNumberRow[];
    onReplaceToken: (number: WhatsAppNumberRow) => void;
}) {
    const { t } = useTranslation();
    const alerts: { key: string; urgent: boolean; node: ReactNode }[] = [];

    for (const number of numbers) {
        const phone = number.display_phone_number ?? '';
        const used = number.daily_limit
            ? number.reached_today / number.daily_limit
            : 0;
        const drafts = number.templates.draft ?? 0;

        if (number.status !== 'active') {
            const names = number.stores.map((s) => s.name).join(', ');
            alerts.push({
                key: `${number.id}-off`,
                urgent: true,
                node: (
                    <NumberAlert
                        urgent
                        action={
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() => onReplaceToken(number)}
                            >
                                {t('Replace token')}
                            </Button>
                        }
                    >
                        {names
                            ? t(
                                  ':number cannot send: its Meta token expired. Messages for :stores are stopped.',
                                  { number: phone, stores: names },
                              )
                            : t(
                                  ':number cannot send: its Meta token expired.',
                                  { number: phone },
                              )}
                    </NumberAlert>
                ),
            });
        }

        if (['YELLOW', 'RED'].includes(number.quality_rating ?? '')) {
            alerts.push({
                key: `${number.id}-quality`,
                urgent: false,
                node: (
                    <NumberAlert>
                        {t(
                            'The quality of :number is :quality. Check which messages customers block.',
                            {
                                number: phone,
                                quality: t(
                                    qualityOf(number.quality_rating).label,
                                ).toLowerCase(),
                            },
                        )}
                    </NumberAlert>
                ),
            });
        }

        if (used >= NEAR_LIMIT) {
            alerts.push({
                key: `${number.id}-limit`,
                urgent: false,
                node: (
                    <NumberAlert>
                        {t(':number has used :share of its daily limit.', {
                            number: phone,
                            share: formatPercent(used),
                        })}
                    </NumberAlert>
                ),
            });
        }

        if (drafts > 0) {
            alerts.push({
                key: `${number.id}-drafts`,
                urgent: false,
                node: (
                    <NumberAlert
                        action={
                            <Button asChild size="sm" variant="outline">
                                <Link
                                    href={templatesIndex({
                                        query: { account: number.id },
                                    })}
                                >
                                    {t('See templates')}
                                </Link>
                            </Button>
                        }
                    >
                        {t(
                            'Draft templates on :number: :count. Automations cannot send them until Meta approves them.',
                            { count: drafts, number: phone },
                        )}
                    </NumberAlert>
                ),
            });
        }
    }

    if (alerts.length === 0) {
        return null;
    }

    return (
        <div className="space-y-2">
            {alerts
                .sort((a, b) => Number(b.urgent) - Number(a.urgent))
                .map(({ key, node }) => (
                    <div key={key}>{node}</div>
                ))}
        </div>
    );
}
