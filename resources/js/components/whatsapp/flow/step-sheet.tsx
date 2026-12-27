import { Trash2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetFooter,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { ButtonFields } from '@/components/whatsapp/flow/button-fields';
import { ConditionEditor } from '@/components/whatsapp/flow/condition-editor';
import { KeywordFields } from '@/components/whatsapp/flow/keyword-fields';
import { ReplyFields } from '@/components/whatsapp/flow/reply-fields';
import { TemplatePreview } from '@/components/whatsapp/template-preview';
import { TemplateStatusBadge } from '@/components/whatsapp/template-status-badge';
import { useTranslation } from '@/hooks/use-translation';
import { confirmationStatusLabels } from '@/lib/order-status';
import {
    categoryLabels,
    settableStatuses,
    stepTitle,
} from '@/lib/whatsapp-flow';
import type { FlowContext } from '@/lib/whatsapp-flow';
import type { WhatsAppFlowNode, WhatsAppTriggerOption } from '@/types';

const help: Record<string, string> = {
    trigger: 'What starts this flow.',
    condition:
        'The flow continues on "Yes" when the order matches, on "No" otherwise, or when there is no order.',
    delay: 'If the order moves on in the meantime, the rest of the flow is dropped.',
    send_template: 'The customer receives this message from this number.',
    send_text:
        'Sent as a normal message, so Meta has nothing to approve. Quiet hours do not hold it.',
    set_status:
        'Only applies while the order is still open. An agent’s decision is never changed.',
    flag_agent:
        'The order goes to the top of the confirmation queue, marked for a call.',
    assign_agent: 'This agent becomes responsible for the order.',
    send_buttons:
        'Sent as a normal message, so Meta has nothing to approve. A tap acts at once.',
    cancel_reasons:
        'The customer picks a reason. Price and delay go to an agent, the others cancel the order.',
    flag_edit:
        'The order goes to the top of the confirmation queue, marked "Edit requested".',
    require_call:
        'Only an agent can confirm this order. It goes to the top of the queue.',
    alert_team:
        'The customer appears in Requests, and the agent of the order gets a notification, or the admins if it has none.',
    tag_order: 'Shown on the order. Customers never see it.',
    stop_bot:
        'No automation answers this customer until someone marks the request as done, or for 24 hours.',
};

type Props = {
    step: WhatsAppFlowNode | null;
    ctx: FlowContext;
    sample: Record<string, string>;
    problem?: string;
    onChange: (step: WhatsAppFlowNode) => void;
    onDelete: () => void;
    onClose: () => void;
};

/** The drawer a step opens. Changes show on the canvas at once. */
export function StepSheet({ step, onClose, onDelete, ...rest }: Props) {
    const { t } = useTranslation();

    return (
        <Sheet
            open={step !== null}
            onOpenChange={(open: boolean) => !open && onClose()}
        >
            {step && (
                <SheetContent className="flex w-full flex-col data-[side=right]:w-full data-[side=right]:sm:max-w-md">
                    <SheetHeader>
                        <SheetTitle>{t(stepTitle(step))}</SheetTitle>
                        <SheetDescription>
                            {t(
                                help[
                                    step.type === 'action'
                                        ? step.data.action
                                        : step.type
                                ],
                            )}
                        </SheetDescription>
                    </SheetHeader>
                    <div className="flex-1 space-y-6 overflow-y-auto px-4 py-1">
                        <StepFields key={step.id} step={step} {...rest} />
                    </div>
                    <SheetFooter className="flex-row justify-between gap-2">
                        {step.type !== 'trigger' ? (
                            <Button
                                type="button"
                                variant="ghost"
                                className="text-destructive hover:text-destructive"
                                onClick={onDelete}
                            >
                                <Trash2 className="size-4" />
                                {t('Remove step')}
                            </Button>
                        ) : (
                            <span />
                        )}
                        <Button type="button" onClick={onClose}>
                            {t('Done')}
                        </Button>
                    </SheetFooter>
                </SheetContent>
            )}
        </Sheet>
    );
}

function StepFields({
    step,
    ctx,
    sample,
    problem,
    onChange,
}: Omit<Props, 'step' | 'onDelete' | 'onClose'> & { step: WhatsAppFlowNode }) {
    const { t } = useTranslation();
    const error = <FieldError errors={[{ message: problem }]} />;

    if (step.type === 'trigger') {
        const { data } = step;
        const list = (categories: WhatsAppTriggerOption['category'][]) => (
            <RadioGroup
                value={data.trigger}
                onValueChange={(value: string) => {
                    const trigger = ctx.triggers.find(
                        (tr) => tr.value === value,
                    );

                    if (trigger) {
                        onChange({
                            ...step,
                            data:
                                trigger.value === 'message_received'
                                    ? {
                                          trigger: 'message_received',
                                          match: 'contains',
                                          keywords: [],
                                      }
                                    : { trigger: trigger.value },
                        });
                    }
                }}
                className="gap-6"
                aria-label={t('Trigger')}
            >
                {categories.map((category) => (
                    <div key={category} className="space-y-1">
                        <p className="mb-2 text-sm font-medium text-muted-foreground">
                            {t(categoryLabels[category])}
                        </p>
                        {ctx.triggers
                            .filter((tr) => tr.category === category)
                            .map((tr) => (
                                <label
                                    key={tr.value}
                                    className="flex cursor-pointer items-center gap-3 rounded-lg px-2 py-2.5 text-sm hover:bg-accent has-data-checked:bg-accent has-data-checked:font-medium"
                                >
                                    <RadioGroupItem value={tr.value} />
                                    {t(tr.label)}
                                </label>
                            ))}
                    </div>
                ))}
            </RadioGroup>
        );

        return (
            <>
                {list(['message'])}
                {data.trigger === 'message_received' && (
                    <KeywordFields
                        data={data}
                        problem={problem}
                        onChange={(next) => onChange({ ...step, data: next })}
                    />
                )}
                {list(['order', 'shipping'])}
            </>
        );
    }

    if (step.type === 'condition') {
        return (
            <>
                <ConditionEditor
                    groups={step.data.groups}
                    ctx={ctx}
                    onChange={(groups) =>
                        onChange({ ...step, data: { groups } })
                    }
                />
                {error}
            </>
        );
    }

    if (step.type === 'delay') {
        const { data } = step;

        return (
            <>
                <Field>
                    <FieldLabel htmlFor="wait_mode">{t('Wait')}</FieldLabel>
                    <Select
                        value={data.mode}
                        onValueChange={(mode: string) =>
                            onChange({
                                ...step,
                                data:
                                    mode === 'at_time'
                                        ? { mode: 'at_time', time: '10:00' }
                                        : {
                                              mode: 'delay',
                                              amount: 2,
                                              unit: 'hours',
                                          },
                            })
                        }
                    >
                        <SelectTrigger id="wait_mode" className="w-full">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="delay">
                                {t('For a length of time')}
                            </SelectItem>
                            <SelectItem value="at_time">
                                {t('Until a time of day')}
                            </SelectItem>
                        </SelectContent>
                    </Select>
                </Field>
                {data.mode === 'at_time' ? (
                    <Field>
                        <FieldLabel htmlFor="wait_time">{t('Time')}</FieldLabel>
                        <Input
                            id="wait_time"
                            type="time"
                            value={data.time}
                            onChange={(e) =>
                                onChange({
                                    ...step,
                                    data: {
                                        mode: 'at_time',
                                        time: e.target.value,
                                    },
                                })
                            }
                        />
                        <FieldDescription>
                            {t(
                                'Morocco time. If it has passed today, the flow waits until tomorrow.',
                            )}
                        </FieldDescription>
                        {error}
                    </Field>
                ) : (
                    <Field>
                        <FieldLabel htmlFor="wait_amount">
                            {t('How long')}
                        </FieldLabel>
                        <div className="flex gap-2">
                            <Input
                                id="wait_amount"
                                type="number"
                                min={1}
                                step={1}
                                className="w-24"
                                value={String(data.amount)}
                                onChange={(e) =>
                                    onChange({
                                        ...step,
                                        data: {
                                            ...data,
                                            amount:
                                                e.target.value === ''
                                                    ? ''
                                                    : Number(e.target.value),
                                        },
                                    })
                                }
                            />
                            <Select
                                value={data.unit}
                                onValueChange={(unit: string) =>
                                    onChange({
                                        ...step,
                                        data: {
                                            ...data,
                                            unit: unit as typeof data.unit,
                                        },
                                    })
                                }
                            >
                                <SelectTrigger
                                    className="flex-1"
                                    aria-label={t('Unit')}
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="minutes">
                                        {t('minutes')}
                                    </SelectItem>
                                    <SelectItem value="hours">
                                        {t('hours')}
                                    </SelectItem>
                                    <SelectItem value="days">
                                        {t('days')}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                        {error}
                    </Field>
                )}
            </>
        );
    }

    const { data } = step;

    if (data.action === 'send_template') {
        const chosen = ctx.templates.find((tpl) => tpl.id === data.template_id);

        return (
            <>
                <Field>
                    <FieldLabel htmlFor="step_template">
                        {t('Template')}
                    </FieldLabel>
                    <Select
                        value={chosen ? String(chosen.id) : ''}
                        onValueChange={(id: string) =>
                            onChange({
                                ...step,
                                data: {
                                    action: 'send_template',
                                    template_id: Number(id),
                                },
                            })
                        }
                    >
                        <SelectTrigger id="step_template" className="w-full">
                            <SelectValue placeholder={t('Choose a template')} />
                        </SelectTrigger>
                        <SelectContent>
                            {ctx.templates.map((tpl) => (
                                <SelectItem key={tpl.id} value={String(tpl.id)}>
                                    {tpl.name}{' '}
                                    <span className="text-muted-foreground">
                                        · {tpl.language.toUpperCase()}
                                    </span>
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    {chosen && chosen.status !== 'approved' && (
                        <FieldDescription className="flex items-center gap-2">
                            <TemplateStatusBadge status={chosen.status} />
                            {t('Nothing is sent until Meta approves it.')}
                        </FieldDescription>
                    )}
                    {error}
                </Field>
                {chosen && (
                    <TemplatePreview
                        headerText={chosen.header_text}
                        body={chosen.body}
                        footer={chosen.footer}
                        buttons={chosen.buttons}
                        values={sample}
                        rtl={chosen.language === 'ar'}
                    />
                )}
            </>
        );
    }

    if (data.action === 'send_buttons') {
        return (
            <>
                <ButtonFields
                    data={data}
                    onChange={(next) => onChange({ ...step, data: next })}
                />
                <ReplyFields
                    data={data}
                    sample={sample}
                    problem={problem}
                    onChange={(next) => onChange({ ...step, data: next })}
                />
            </>
        );
    }

    if (data.action === 'tag_order') {
        return (
            <Field>
                <FieldLabel htmlFor="step_tag">{t('Label')}</FieldLabel>
                <Input
                    id="step_tag"
                    maxLength={30}
                    value={data.tag}
                    onChange={(e) =>
                        onChange({
                            ...step,
                            data: { action: 'tag_order', tag: e.target.value },
                        })
                    }
                />
                {error}
            </Field>
        );
    }

    if (data.action === 'require_call') {
        return (
            <Field>
                <FieldLabel htmlFor="step_call">{t('When to call')}</FieldLabel>
                <Select
                    value={data.mode}
                    onValueChange={(mode: string) =>
                        onChange({
                            ...step,
                            data: {
                                action: 'require_call',
                                mode: mode as typeof data.mode,
                            },
                        })
                    }
                >
                    <SelectTrigger id="step_call" className="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="first">
                            {t('Before any confirmation request')}
                        </SelectItem>
                        <SelectItem value="confirm">
                            {t('Even after a tap on Confirm')}
                        </SelectItem>
                    </SelectContent>
                </Select>
            </Field>
        );
    }

    if (data.action === 'send_text') {
        return (
            <ReplyFields
                data={data}
                sample={sample}
                problem={problem}
                onChange={(next) => onChange({ ...step, data: next })}
            />
        );
    }

    if (data.action === 'set_status') {
        return (
            <Field>
                <FieldLabel htmlFor="step_status">{t('New status')}</FieldLabel>
                <Select
                    value={data.status}
                    onValueChange={(status: string) =>
                        onChange({
                            ...step,
                            data: {
                                action: 'set_status',
                                status: status as typeof data.status,
                            },
                        })
                    }
                >
                    <SelectTrigger id="step_status" className="w-full">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {settableStatuses.map((status) => (
                            <SelectItem key={status} value={status}>
                                {t(confirmationStatusLabels[status])}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                {data.status === 'cancelled' && (
                    <FieldDescription>
                        {t('The reason is recorded as "client unreachable".')}
                    </FieldDescription>
                )}
            </Field>
        );
    }

    if (data.action === 'assign_agent') {
        return (
            <Field>
                <FieldLabel htmlFor="step_agent">{t('Agent')}</FieldLabel>
                <Select
                    value={data.agent_id ? String(data.agent_id) : ''}
                    onValueChange={(id: string) =>
                        onChange({
                            ...step,
                            data: {
                                action: 'assign_agent',
                                agent_id: Number(id),
                            },
                        })
                    }
                >
                    <SelectTrigger id="step_agent" className="w-full">
                        <SelectValue placeholder={t('Choose an agent')} />
                    </SelectTrigger>
                    <SelectContent>
                        {ctx.agents.map((agent) => (
                            <SelectItem key={agent.id} value={String(agent.id)}>
                                {agent.name}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                {ctx.agents.length === 0 && (
                    <FieldDescription>
                        {t('You have no confirmation agent yet.')}
                    </FieldDescription>
                )}
                {error}
            </Field>
        );
    }

    return null;
}
