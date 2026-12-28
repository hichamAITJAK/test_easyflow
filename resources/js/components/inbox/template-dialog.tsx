import { LayoutTemplate, Send } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { Label } from '@/components/ui/label';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Skeleton } from '@/components/ui/skeleton';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { fetchTemplates, sendTemplate } from '@/lib/inbox-api';
import { MessagesApiError, NO_CONNECTION } from '@/lib/messages-api';
import type { InboxMessage, InboxState, InboxTemplate } from '@/types/inbox';

const wording = (error: unknown): string =>
    error instanceof MessagesApiError ? error.message : NO_CONNECTION;

/**
 * Choose an approved template, read as the customer will. The only way
 * to write once 24 hours have passed.
 */
export function TemplateDialog({
    chatId,
    open,
    onOpenChange,
    onSent,
}: {
    chatId: number;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    onSent: (state: InboxState, message: InboxMessage) => void;
}) {
    const { t } = useTranslation();

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="flex max-h-[85dvh] flex-col sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{t('Send a template')}</DialogTitle>
                    <DialogDescription>
                        {t(
                            'Templates approved by Meta can be sent at any time. Meta may charge for them.',
                        )}
                    </DialogDescription>
                </DialogHeader>
                {/* Mounted with the dialog: each opening asks again. */}
                <Choice
                    chatId={chatId}
                    onSent={(state, message) => {
                        onSent(state, message);
                        onOpenChange(false);
                    }}
                />
            </DialogContent>
        </Dialog>
    );
}

function Choice({
    chatId,
    onSent,
}: {
    chatId: number;
    onSent: (state: InboxState, message: InboxMessage) => void;
}) {
    const { t } = useTranslation();
    const [data, setData] = useState<{
        order: string | null;
        templates: InboxTemplate[];
    } | null>(null);
    const [picked, setPicked] = useState('');
    const [sending, setSending] = useState(false);
    const [error, setError] = useState<string | null>(null);
    /** One key per template picked: a second click never sends twice. */
    const key = useRef('');

    useEffect(() => {
        const controller = new AbortController();

        fetchTemplates(chatId, controller.signal)
            .then(setData)
            .catch((reason: unknown) => {
                if (!controller.signal.aborted) {
                    setError(wording(reason));
                }
            });

        return () => controller.abort();
    }, [chatId]);

    const submit = () => {
        setSending(true);
        setError(null);

        sendTemplate(chatId, key.current, Number(picked))
            .then(({ message, ...state }) => onSent(state, message))
            .catch((reason: unknown) => {
                setError(wording(reason));
                setSending(false);
            });
    };

    return (
        <>
            <div className="-mx-1 min-h-0 flex-1 overflow-y-auto px-1">
                {data === null ? (
                    !error && (
                        <div className="space-y-2" aria-hidden>
                            <Skeleton className="h-24 rounded-lg" />
                            <Skeleton className="h-24 rounded-lg" />
                        </div>
                    )
                ) : data.templates.length === 0 ? (
                    <Empty className="py-8">
                        <EmptyHeader>
                            <EmptyMedia variant="icon">
                                <LayoutTemplate />
                            </EmptyMedia>
                            <EmptyTitle>{t('No template to send')}</EmptyTitle>
                            <EmptyDescription>
                                {data.order === null
                                    ? t(
                                          'This customer has no order to fill a template from. A template without variables, approved by Meta, would appear here.',
                                      )
                                    : t(
                                          'This number has no template approved by Meta yet.',
                                      )}
                            </EmptyDescription>
                        </EmptyHeader>
                    </Empty>
                ) : (
                    <RadioGroup
                        value={picked}
                        onValueChange={(value) => {
                            key.current = `t-${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
                            setPicked(value);
                        }}
                        aria-label={t('Template')}
                        className="gap-2"
                    >
                        {data.templates.map((template) => (
                            <Label
                                key={template.id}
                                htmlFor={`template-${template.id}`}
                                className="flex cursor-pointer items-start gap-3 rounded-lg border p-3 font-normal hover:bg-muted/50 has-data-[state=checked]:border-primary has-data-[state=checked]:bg-accent/60"
                            >
                                <RadioGroupItem
                                    id={`template-${template.id}`}
                                    value={String(template.id)}
                                    className="mt-0.5"
                                />
                                <span className="min-w-0 flex-1 space-y-1.5">
                                    <span className="flex flex-wrap items-center gap-1.5">
                                        <span className="min-w-0 font-medium break-words">
                                            {template.name.replaceAll('_', ' ')}
                                        </span>
                                        <Badge variant="outline">
                                            {template.language.toUpperCase()}
                                        </Badge>
                                        {template.category === 'marketing' && (
                                            <Badge variant="secondary">
                                                {t('Marketing')}
                                            </Badge>
                                        )}
                                    </span>
                                    <span
                                        dir="auto"
                                        className="block text-sm leading-relaxed break-words whitespace-pre-wrap text-muted-foreground"
                                    >
                                        {template.body}
                                    </span>
                                    {template.buttons.length > 0 && (
                                        <span
                                            dir="auto"
                                            className="block text-xs text-muted-foreground"
                                        >
                                            {t('Buttons')}:{' '}
                                            {template.buttons.join(' · ')}
                                        </span>
                                    )}
                                </span>
                            </Label>
                        ))}
                    </RadioGroup>
                )}
            </div>

            {error && (
                <p
                    role="alert"
                    className="text-sm font-medium text-destructive-text"
                >
                    {t(error)}
                </p>
            )}

            <DialogFooter className="items-center">
                {data?.order && data.templates.length > 0 && (
                    <p className="mr-auto text-sm text-muted-foreground">
                        {t('Filled in from order :reference', {
                            reference: data.order,
                        })}
                    </p>
                )}
                <Button disabled={!picked || sending} onClick={submit}>
                    {sending ? <Spinner /> : <Send />}
                    {t('Send')}
                </Button>
            </DialogFooter>
        </>
    );
}
