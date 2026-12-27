import { Link } from '@inertiajs/react';
import { ArrowRight, KeyRound, Send, Settings, Store } from 'lucide-react';
import type { ReactNode } from 'react';
import { WhatsAppIcon } from '@/components/icons/whatsapp-icon';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { LimitMeter } from '@/components/whatsapp/number/limit-meter';
import {
    DefaultBadge,
    NumberStatusBadge,
} from '@/components/whatsapp/number/number-badges';
import type { NumberDialogKind } from '@/components/whatsapp/number/number-dialogs';
import { NumberMenu } from '@/components/whatsapp/number/number-menu';
import { useTranslation } from '@/hooks/use-translation';
import { cn } from '@/lib/utils';
import { formatCount } from '@/lib/whatsapp-campaign';
import { qualityOf } from '@/lib/whatsapp-number';
import { index as automationsIndex } from '@/routes/whatsapp/automations';
import { show } from '@/routes/whatsapp/numbers';
import { index as templatesIndex } from '@/routes/whatsapp/templates';
import type { WhatsAppNumberRow } from '@/types';

function Stat({
    label,
    value,
    children,
}: {
    label: string;
    value: ReactNode;
    children?: ReactNode;
}) {
    return (
        <div className="min-w-0 space-y-1 bg-card px-4 py-3 text-xs text-muted-foreground">
            <dt>{label}</dt>
            <dd className="text-base font-semibold text-foreground tabular-nums">
                {value}
            </dd>
            {children}
        </div>
    );
}

const linkClass =
    'inline-flex items-center gap-1 pt-0.5 font-semibold text-primary hover:underline dark:text-foreground';

/** One linked number: can it send, how healthy it is, what runs on it. */
export function NumberRowCard({
    number,
    onOpen,
}: {
    number: WhatsAppNumberRow;
    onOpen: (kind: NumberDialogKind) => void;
}) {
    const { t } = useTranslation();
    const active = number.status === 'active';
    const quality = qualityOf(number.quality_rating);
    const query = { query: { account: number.id } };
    const total = Object.values(number.templates).reduce((a, b) => a + b, 0);

    return (
        <Card
            className={cn(
                'gap-0 py-0',
                !active && 'ring-destructive/35 dark:ring-destructive/45',
            )}
        >
            <div className="flex flex-wrap items-center gap-3 p-4">
                <span
                    aria-hidden
                    className={cn(
                        'flex size-11 shrink-0 items-center justify-center rounded-xl',
                        active
                            ? 'bg-success/12 text-success-text'
                            : 'bg-destructive/10 text-destructive-text',
                    )}
                >
                    <WhatsAppIcon className="size-5.5" />
                </span>
                <div className="min-w-0 flex-1 basis-56">
                    <div className="flex flex-wrap items-center gap-2">
                        <Link
                            href={show(number.id)}
                            className="text-base font-semibold tabular-nums hover:underline"
                        >
                            {number.display_phone_number}
                        </Link>
                        {number.is_default && <DefaultBadge />}
                        <NumberStatusBadge status={number.status} />
                    </div>
                    <p className="truncate text-muted-foreground">
                        {number.verified_name}
                    </p>
                </div>
                <div className="flex gap-2 max-sm:w-full">
                    {active ? (
                        <Button
                            type="button"
                            variant="outline"
                            className="max-sm:flex-1"
                            onClick={() => onOpen('test')}
                        >
                            <Send />
                            {t('Send a test')}
                        </Button>
                    ) : (
                        <Button
                            type="button"
                            variant="outline"
                            className="max-sm:flex-1"
                            onClick={() => onOpen('token')}
                        >
                            <KeyRound />
                            {t('Replace token')}
                        </Button>
                    )}
                    <Button asChild className="max-sm:flex-1">
                        <Link href={show(number.id)}>
                            <Settings />
                            {t('Manage')}
                        </Link>
                    </Button>
                    <NumberMenu number={number} onOpen={onOpen} manage />
                </div>
            </div>

            <dl className="grid gap-px border-y bg-border sm:grid-cols-2 xl:grid-cols-4">
                <Stat
                    label={t('Quality')}
                    value={
                        <span
                            className={cn(
                                'flex items-center gap-2',
                                quality.tone,
                            )}
                        >
                            <span
                                aria-hidden
                                className="size-2 rounded-full bg-current"
                            />
                            {t(quality.label)}
                        </span>
                    }
                >
                    <p>{t(quality.hint)}</p>
                </Stat>
                <Stat
                    label={t('Customers reached, last 24 hours')}
                    value={
                        <>
                            {formatCount(number.reached_today)}
                            {number.daily_limit !== null && (
                                <span className="text-xs font-medium text-muted-foreground">
                                    {' '}
                                    / {formatCount(number.daily_limit)}
                                </span>
                            )}
                        </>
                    }
                >
                    {number.daily_limit !== null ? (
                        <>
                            <LimitMeter
                                used={number.reached_today}
                                limit={number.daily_limit}
                                label={t('Daily limit used')}
                            />
                            <p className="pt-0.5">
                                {t('Shared by all numbers of one Meta account')}
                            </p>
                        </>
                    ) : (
                        <p>
                            {number.messaging_tier
                                ? t('No daily limit')
                                : t('Meta has not reported the limit yet')}
                        </p>
                    )}
                </Stat>
                <Stat
                    label={t('Templates')}
                    value={
                        <>
                            {number.templates.approved ?? 0}{' '}
                            <span className="text-xs font-medium text-muted-foreground">
                                {t('approved of :total', { total })}
                            </span>
                        </>
                    }
                >
                    <p>
                        {t('Drafts: :drafts · Rejected: :rejected', {
                            drafts: number.templates.draft ?? 0,
                            rejected: number.templates.rejected ?? 0,
                        })}
                    </p>
                    <Link href={templatesIndex(query)} className={linkClass}>
                        {t('Open templates')}
                        <ArrowRight className="size-3" />
                    </Link>
                </Stat>
                <Stat
                    label={t('Automations')}
                    value={
                        <>
                            {number.automations.length}{' '}
                            <span className="text-xs font-medium text-muted-foreground">
                                {t('switched on')}
                            </span>
                        </>
                    }
                >
                    <p
                        className="truncate"
                        title={number.automations.join(', ')}
                    >
                        {number.automations.join(', ') ||
                            t('None is switched on')}
                    </p>
                    <Link href={automationsIndex(query)} className={linkClass}>
                        {t('Open automations')}
                        <ArrowRight className="size-3" />
                    </Link>
                </Stat>
            </dl>

            <div className="flex flex-wrap items-center gap-1.5 px-4 py-2.5 text-muted-foreground">
                <span className="mr-1">{t('Sends for')}</span>
                {number.stores.map((store) => (
                    <Badge key={store.id} variant="outline">
                        <Store />
                        {store.name}
                    </Badge>
                ))}
                {number.is_default ? (
                    <Badge
                        variant="outline"
                        className="border-dashed text-muted-foreground"
                    >
                        {t('every store without its own number')}
                    </Badge>
                ) : (
                    number.stores.length === 0 && t('No store yet')
                )}
                <Button
                    type="button"
                    variant="link"
                    size="sm"
                    className="ml-auto px-0 dark:text-foreground"
                    onClick={() => onOpen('stores')}
                >
                    {t('Choose stores')}
                </Button>
            </div>
        </Card>
    );
}
