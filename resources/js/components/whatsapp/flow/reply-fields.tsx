import { Button } from '@/components/ui/button';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Textarea } from '@/components/ui/textarea';
import { TemplatePreview } from '@/components/whatsapp/template-preview';
import { useTranslation } from '@/hooks/use-translation';
import { needsOrder, replyVariables } from '@/lib/whatsapp-flow';
import type { WhatsAppButtonsAction, WhatsAppReplyAction } from '@/types';

/** The free text a customer gets back, with what it can say about them. */
export function ReplyFields<
    T extends WhatsAppReplyAction | WhatsAppButtonsAction,
>({
    data,
    sample,
    problem,
    onChange,
}: {
    data: T;
    sample: Record<string, string>;
    problem?: string;
    onChange: (data: T) => void;
}) {
    const { t } = useTranslation();

    const insert = (name: string) => {
        const textarea = document.getElementById(
            'reply_text',
        ) as HTMLTextAreaElement | null;
        const token = `{{${name}}}`;
        const start = textarea?.selectionStart ?? data.text.length;
        const end = textarea?.selectionEnd ?? start;

        onChange({
            ...data,
            text: data.text.slice(0, start) + token + data.text.slice(end),
        });
        requestAnimationFrame(() => {
            textarea?.focus();
            textarea?.setSelectionRange(
                start + token.length,
                start + token.length,
            );
        });
    };

    return (
        <>
            <Field data-invalid={Boolean(problem) || undefined}>
                <FieldLabel htmlFor="reply_text">{t('Your reply')}</FieldLabel>
                <Textarea
                    id="reply_text"
                    dir="auto"
                    rows={5}
                    maxLength={1000}
                    value={data.text}
                    onChange={(e) =>
                        onChange({ ...data, text: e.target.value })
                    }
                    aria-invalid={Boolean(problem) || undefined}
                />
                <div className="flex flex-wrap gap-1.5">
                    {Object.entries(replyVariables).map(([name, label]) => (
                        <Button
                            key={name}
                            type="button"
                            variant="outline"
                            size="xs"
                            onClick={() => insert(name)}
                        >
                            {t(label)}
                        </Button>
                    ))}
                </div>
                <FieldError errors={[{ message: problem }]} />
            </Field>

            {needsOrder(data.text) && (
                <Field>
                    <FieldLabel htmlFor="reply_without_order">
                        {t('If the customer has no order')}
                    </FieldLabel>
                    <Textarea
                        id="reply_without_order"
                        dir="auto"
                        rows={3}
                        maxLength={1000}
                        value={data.text_without_order}
                        onChange={(e) =>
                            onChange({
                                ...data,
                                text_without_order: e.target.value,
                            })
                        }
                    />
                    <FieldDescription>
                        {t('Leave empty to send nothing.')}
                    </FieldDescription>
                </Field>
            )}

            <TemplatePreview
                body={data.text}
                buttons={
                    data.action === 'send_buttons'
                        ? data.buttons.map((b) => ({
                              type: 'quick_reply' as const,
                              ...b,
                          }))
                        : undefined
                }
                values={sample}
                rtl={/^\P{L}*\p{Script=Arabic}/u.test(data.text)}
            />
        </>
    );
}
