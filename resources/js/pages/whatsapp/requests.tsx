import { Head, Link, router } from '@inertiajs/react';
import { BotOff, Check, MessagesSquare, Phone } from 'lucide-react';
import { WhatsAppIcon } from '@/components/icons/whatsapp-icon';
import { OrderLink } from '@/components/orders/order-link';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import { formatDateTime } from '@/lib/format';
import { index as inbox } from '@/routes/inbox';
import { resolve } from '@/routes/whatsapp/requests';
import type {
    WhatsAppAccount,
    WhatsAppAccountSummary,
    WhatsAppRequest,
} from '@/types';

/** What the customer did. An automation's own name says it otherwise. */
const reasons: Record<string, string> = {
    agent: 'Asks for a person',
    call_later: 'Wants to be called later',
    postpone: 'Wants another delivery day',
    other_day: 'Wants another delivery day',
    tomorrow: 'Wants the delivery tomorrow',
    delivery_cancel: 'No longer wants the parcel',
    problem: 'Has a problem with the order',
    rate_bad: 'Is not satisfied',
    save_sale: 'Wants to cancel: price or delay',
    products: 'Asks about your products',
    delivery_delayed: 'The parcel is late',
};

/** The customers who wait for a person, latest first. */
export default function WhatsAppRequests({
    account,
    accounts,
    alerts,
}: {
    account: WhatsAppAccount | null;
    accounts: WhatsAppAccountSummary[];
    alerts: WhatsAppRequest[];
}) {
    const { t } = useTranslation();

    return (
        <WhatsAppLayout account={account} accounts={accounts}>
            <Head title={t('Requests')} />

            <div className="space-y-1">
                <h2 className="text-xl font-semibold tracking-tight">
                    {t('Requests')}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {t(
                        'Customers waiting for a person. Call or write to them, then mark the request as done.',
                    )}
                </p>
            </div>

            {alerts.length === 0 ? (
                <Empty className="border py-14">
                    <EmptyHeader>
                        <EmptyMedia variant="icon">
                            <MessagesSquare />
                        </EmptyMedia>
                        <EmptyTitle>{t('Nobody is waiting')}</EmptyTitle>
                        <EmptyDescription>
                            {t(
                                'A customer appears here when an automation needs one of you.',
                            )}
                        </EmptyDescription>
                    </EmptyHeader>
                </Empty>
            ) : (
                <ul className="divide-y overflow-hidden rounded-xl border bg-card">
                    {alerts.map((alert) => (
                        <li
                            key={alert.id}
                            className="flex flex-wrap items-center gap-x-6 gap-y-3 px-4 py-4"
                        >
                            <div className="min-w-0 flex-1 basis-72 space-y-1">
                                <div className="flex flex-wrap items-center gap-2">
                                    <p className="font-medium">
                                        {reasons[alert.reason]
                                            ? t(reasons[alert.reason])
                                            : alert.automation_name}
                                    </p>
                                    {alert.paused && (
                                        <Badge variant="outline">
                                            <BotOff />
                                            {t('Bot stopped')}
                                        </Badge>
                                    )}
                                </div>
                                {alert.message && (
                                    <p
                                        dir="auto"
                                        className="line-clamp-3 text-sm break-words"
                                    >
                                        {alert.message}
                                    </p>
                                )}
                                <div className="flex flex-wrap gap-x-2 text-sm text-muted-foreground">
                                    <span className="tabular-nums">
                                        {alert.phone}
                                    </span>
                                    {alert.customer_name && (
                                        <span>· {alert.customer_name}</span>
                                    )}
                                    {alert.order_id && (
                                        <OrderLink orderId={alert.order_id}>
                                            {t('Order :reference', {
                                                reference:
                                                    alert.order_reference ??
                                                    alert.order_id,
                                            })}
                                        </OrderLink>
                                    )}
                                    {alert.updated_at && (
                                        <span>
                                            · {formatDateTime(alert.updated_at)}
                                        </span>
                                    )}
                                </div>
                            </div>
                            <div className="flex flex-wrap gap-2">
                                <Button asChild variant="outline" size="sm">
                                    <a href={`tel:+${alert.whatsapp}`}>
                                        <Phone className="size-4" />
                                        {t('Call')}
                                    </a>
                                </Button>
                                <Button asChild variant="outline" size="sm">
                                    {alert.chat_id ? (
                                        <Link
                                            href={inbox({
                                                query: { chat: alert.chat_id },
                                            })}
                                        >
                                            <WhatsAppIcon className="size-4" />
                                            {t('Open chat')}
                                        </Link>
                                    ) : (
                                        <a
                                            href={`https://wa.me/${alert.whatsapp}`}
                                            target="_blank"
                                            rel="noreferrer"
                                        >
                                            <WhatsAppIcon className="size-4" />
                                            {t('Write')}
                                        </a>
                                    )}
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    onClick={() =>
                                        router.post(
                                            resolve(alert.id).url,
                                            {},
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    <Check className="size-4" />
                                    {t('Mark as done')}
                                </Button>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </WhatsAppLayout>
    );
}
