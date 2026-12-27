import { router } from '@inertiajs/react';
import { History } from 'lucide-react';
import { useState } from 'react';
import { OrderLink } from '@/components/orders/order-link';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyTitle,
} from '@/components/ui/empty';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
    SheetTrigger,
} from '@/components/ui/sheet';
import { useTranslation } from '@/hooks/use-translation';
import { formatDateTime } from '@/lib/format';
import { confirmationStatusLabels } from '@/lib/order-status';
import type { Translate } from '@/lib/whatsapp-flow';
import type {
    OrderConfirmationStatus,
    WhatsAppAutomationRun,
    WhatsAppTriggerOption,
} from '@/types';

const statusLabels: Record<WhatsAppAutomationRun['status'], string> = {
    running: 'Running',
    waiting: 'Waiting',
    done: 'Finished',
    dropped: 'Dropped',
    failed: 'Failed',
};

const reasons: Record<string, string> = {
    order_moved_on: 'the order moved on',
    order_deleted: 'the order was deleted',
    automation_off: 'the automation was switched off',
    step_removed: 'the next step was removed',
    already_handled: 'the order was already handled',
    agent_missing: 'the agent is gone',
    number_inactive: 'the number is not active',
    template_not_approved: 'the template is not approved',
    no_order: 'the customer has no order',
    no_message: 'there is no message to answer',
    opted_out: 'the customer unsubscribed',
    no_phone: 'the order has no phone number',
    call_first: 'an agent must call first',
    already_asked: 'a confirmation request was just sent',
};

function stepLine(
    step: WhatsAppAutomationRun['steps'][number],
    triggers: WhatsAppTriggerOption[],
    t: Translate,
): string {
    const reason = t(reasons[step.detail ?? ''] ?? 'unknown reason');

    if (step.result === 'dropped') {
        return t('Dropped: :reason', { reason });
    }

    if (step.result === 'skipped') {
        return t('Skipped: :reason', { reason });
    }

    switch (step.type) {
        case 'trigger':
            if (step.result === 'message_received') {
                return step.detail
                    ? t('The customer wrote ":word"', { word: step.detail })
                    : t('The customer wrote');
            }

            return t(
                triggers.find((tr) => tr.value === step.result)?.label ??
                    step.result,
            );
        case 'condition':
            return step.result === 'yes'
                ? t('Condition met')
                : t('Condition not met');
        case 'wait': {
            const time = step.detail ? formatDateTime(step.detail) : '';

            return step.result === 'quiet_hours'
                ? t('Quiet hours, held until :time', { time })
                : t('Waits until :time', { time });
        }
        case 'send_template':
            return step.result === 'sent'
                ? t('Sent :name', { name: step.detail ?? '' })
                : t('Could not send :name', { name: step.detail ?? '' });
        case 'send_text':
        case 'send_buttons':
        case 'cancel_reasons':
            return step.result === 'sent'
                ? t('Reply sent')
                : t('Could not send the reply');
        case 'set_status':
            return t('Status changed to :status', {
                status: t(
                    confirmationStatusLabels[
                        step.detail as OrderConfirmationStatus
                    ],
                ),
            });
        case 'flag_edit':
        case 'require_call':
        case 'flag_agent':
            return t('Handed over to an agent');
        case 'assign_agent':
            return t('Assigned to :name', { name: step.detail ?? '' });
        case 'alert_team':
            return t('Team alerted');
        case 'stop_bot':
            return t('Bot stopped for this customer');
        case 'tag_order':
            return t('Labelled ":tag"', { tag: t(step.detail ?? '') });
        default:
            return t('Something went wrong here');
    }
}

/** What the flow did each time, latest first. */
export function RunsSheet({
    runs,
    triggers,
}: {
    runs: WhatsAppAutomationRun[];
    triggers: WhatsAppTriggerOption[];
}) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);

    return (
        <Sheet
            open={open}
            onOpenChange={(next: boolean) => {
                setOpen(next);

                if (next) {
                    router.reload({ only: ['runs'] });
                }
            }}
        >
            <SheetTrigger asChild>
                <Button type="button" variant="ghost">
                    <History className="size-4" />
                    <span className="max-sm:sr-only">{t('Activity')}</span>
                </Button>
            </SheetTrigger>
            <SheetContent className="flex w-full flex-col data-[side=right]:w-full data-[side=right]:sm:max-w-md">
                <SheetHeader>
                    <SheetTitle>{t('Activity')}</SheetTitle>
                    <SheetDescription>
                        {t('The last 30 times this flow ran.')}
                    </SheetDescription>
                </SheetHeader>
                <div className="flex-1 overflow-y-auto px-4 pb-4">
                    {runs.length === 0 ? (
                        <Empty className="border-0 py-10">
                            <EmptyHeader>
                                <EmptyTitle>{t('Nothing yet')}</EmptyTitle>
                                <EmptyDescription>
                                    {t(
                                        'Each time this flow runs, it shows here step by step.',
                                    )}
                                </EmptyDescription>
                            </EmptyHeader>
                        </Empty>
                    ) : (
                        <ul className="divide-y">
                            {runs.map((run) => (
                                <li key={run.id} className="space-y-2 py-4">
                                    <div className="flex items-center justify-between gap-3">
                                        {run.order_id === null ? (
                                            <span className="text-sm text-muted-foreground">
                                                {t('Customer without an order')}
                                            </span>
                                        ) : (
                                            <OrderLink orderId={run.order_id}>
                                                {run.order_reference ??
                                                    `#${run.order_id}`}
                                            </OrderLink>
                                        )}
                                        <Badge
                                            variant={
                                                run.status === 'failed'
                                                    ? 'destructive'
                                                    : 'secondary'
                                            }
                                        >
                                            {t(statusLabels[run.status])}
                                        </Badge>
                                    </div>
                                    <ol className="space-y-1 text-sm">
                                        {run.steps.map((step, i) => (
                                            <li
                                                key={i}
                                                className="flex justify-between gap-3"
                                            >
                                                <span>
                                                    {stepLine(
                                                        step,
                                                        triggers,
                                                        t,
                                                    )}
                                                </span>
                                                <time
                                                    dateTime={step.at}
                                                    className="shrink-0 text-xs leading-5 text-muted-foreground tabular-nums"
                                                >
                                                    {formatDateTime(step.at)}
                                                </time>
                                            </li>
                                        ))}
                                    </ol>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}
