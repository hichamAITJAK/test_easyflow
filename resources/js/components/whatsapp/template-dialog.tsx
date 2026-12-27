import { router } from '@inertiajs/react';
import { Plus, Send, X } from 'lucide-react';
import { useMemo, useState } from 'react';
import { toast } from 'sonner';
import { Alert, AlertDescription } from '@/components/ui/alert';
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
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { TemplatePreview } from '@/components/whatsapp/template-preview';
import { useTranslation } from '@/hooks/use-translation';
import { buttonActions } from '@/lib/whatsapp-flow';
import { isRtl, templateLanguages } from '@/lib/whatsapp-template';
import {
    store as storeTemplate,
    update as updateTemplate,
} from '@/routes/whatsapp/templates';
import type {
    WhatsAppTemplate,
    WhatsAppTemplateButton,
    WhatsAppTemplateCategory,
    WhatsAppTemplateLanguage,
} from '@/types';

type Draft = {
    name: string;
    language: WhatsAppTemplate['language'];
    category: WhatsAppTemplateCategory;
    header_text: string;
    body: string;
    footer: string;
    buttons: WhatsAppTemplateButton[];
};

const BUTTON_PAYLOADS = Object.keys(buttonActions);

const emptyDraft = (): Draft => ({
    name: '',
    language: 'fr',
    category: 'utility',
    header_text: '',
    body: '',
    footer: '',
    buttons: [],
});

const fromTemplate = (template: WhatsAppTemplate): Draft => ({
    name: template.name,
    language: template.language,
    category: template.category,
    header_text: template.header_text ?? '',
    body: template.body,
    footer: template.footer ?? '',
    buttons: (template.buttons ?? []).map((b) => ({ ...b })),
});

/** Meta's rule for names, applied while typing. */
const toMetaName = (value: string): string =>
    value
        .normalize('NFD')
        .toLowerCase()
        .replace(/[\s-]+/g, '_')
        .replace(/[^a-z0-9_]/g, '');

function Counter({ value, max }: { value: string; max: number }) {
    return (
        <span className="text-xs text-muted-foreground tabular-nums">
            {value.length}/{max}
        </span>
    );
}

/**
 * Template editor (UC-W2): fields on the left, the WhatsApp bubble on
 * the right, updating as you type. Saves as a draft or submits to Meta
 * in one step. Quick-reply payloads are fixed to what the bot
 * understands so a wrongly spelled "confirm" never silently breaks the
 * flow.
 */
type DialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    template: WhatsAppTemplate | null;
    variables: string[];
    sample: Record<string, string>;
    /** The number a new template belongs to. */
    accountId: number;
};

export function TemplateDialog({ open, onOpenChange, ...rest }: DialogProps) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            {/* Mounted per opening: the form starts from the template it
                was opened with, with no state to resync. */}
            {open && (
                <TemplateForm
                    key={rest.template?.id ?? 'new'}
                    onOpenChange={onOpenChange}
                    {...rest}
                />
            )}
        </Dialog>
    );
}

function TemplateForm({
    onOpenChange,
    template,
    variables,
    sample,
    accountId,
}: Omit<DialogProps, 'open'>) {
    const { t } = useTranslation();
    const [draft, setDraft] = useState<Draft>(() =>
        template ? fromTemplate(template) : emptyDraft(),
    );
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState<'save' | 'submit' | null>(
        null,
    );

    const locked = Boolean(template?.meta_template_id);

    const set = <K extends keyof Draft>(key: K, value: Draft[K]) =>
        setDraft((d) => ({ ...d, [key]: value }));

    const insertVariable = (name: string) => {
        const textarea = document.getElementById(
            'template_body',
        ) as HTMLTextAreaElement | null;
        const token = `{{${name}}}`;

        if (!textarea) {
            set('body', draft.body + token);

            return;
        }

        const start = textarea.selectionStart ?? draft.body.length;
        const end = textarea.selectionEnd ?? start;
        const next = draft.body.slice(0, start) + token + draft.body.slice(end);
        set('body', next);
        requestAnimationFrame(() => {
            textarea.focus();
            textarea.setSelectionRange(
                start + token.length,
                start + token.length,
            );
        });
    };

    const addButton = () =>
        set('buttons', [
            ...draft.buttons,
            {
                type: 'quick_reply',
                text: '',
                payload:
                    BUTTON_PAYLOADS.find(
                        (p) => !draft.buttons.some((b) => b.payload === p),
                    ) ?? null,
            },
        ]);

    const payload = useMemo(
        () => ({
            name: draft.name,
            language: draft.language,
            category: draft.category,
            header_type: draft.header_text.trim() ? 'text' : null,
            header_text: draft.header_text.trim() || null,
            body: draft.body,
            footer: draft.footer.trim() || null,
            buttons: draft.buttons.map((b) => ({
                text: b.text.trim(),
                payload: b.payload ?? null,
            })),
        }),
        [draft],
    );

    const missing = () => {
        const found: Record<string, string> = {};

        if (!draft.name.trim()) {
            found.name = t('Give the template a name.');
        }

        if (!draft.body.trim()) {
            found.body = t('Write the message.');
        }

        draft.buttons.forEach((button, index) => {
            if (!button.text.trim()) {
                found[`buttons.${index}.text`] = t('Write the button text.');
            }
        });

        return found;
    };

    const send = (submit: boolean) => {
        const found = missing();
        setErrors(found);

        if (Object.keys(found).length > 0) {
            return;
        }

        setProcessing(submit ? 'submit' : 'save');

        const options = {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
            onError: (e: Record<string, string>) => {
                setErrors(e);

                // Meta refused a new template, but the draft is saved:
                // sending this form again would create it twice.
                if (!template && e.submit) {
                    onOpenChange(false);
                    toast.error(e.submit, {
                        description: t('It is saved as a draft.'),
                        duration: 10000,
                    });
                }
            },
            onFinish: () => setProcessing(null),
        };

        if (template) {
            router.patch(
                updateTemplate(template.id).url,
                { ...payload, submit },
                options,
            );
        } else {
            router.post(
                storeTemplate().url,
                { ...payload, submit, whatsapp_account_id: accountId },
                options,
            );
        }
    };

    return (
        <DialogContent className="flex max-h-[calc(100dvh-2rem)] flex-col gap-0 p-0 sm:max-w-5xl">
            <DialogHeader className="border-b py-4 pr-12 pl-5">
                <DialogTitle>
                    {template ? t('Edit template') : t('New template')}
                </DialogTitle>
                <DialogDescription>
                    {locked
                        ? t(
                              'Name and language are fixed once Meta knows the template. Changing the text sends it back to review.',
                          )
                        : t(
                              'Write it in the language your customers read. Meta reviews it, usually within minutes, sometimes a day.',
                          )}
                </DialogDescription>
            </DialogHeader>

            <div className="grid min-h-0 gap-6 overflow-y-auto p-5 lg:grid-cols-[minmax(0,1fr)_340px]">
                <div className="min-w-0 space-y-5">
                    {template?.status === 'approved' && (
                        <Alert className="border-warning/40 bg-warning/12">
                            <AlertDescription className="text-foreground">
                                {t(
                                    'This template is approved. Once you change it, nothing sends it until Meta approves the new version.',
                                )}
                            </AlertDescription>
                        </Alert>
                    )}
                    {template?.status === 'rejected' &&
                        template.rejection_reason && (
                            <Alert variant="destructive">
                                <AlertDescription>
                                    {t('Meta: :reason', {
                                        reason: template.rejection_reason,
                                    })}
                                </AlertDescription>
                            </Alert>
                        )}
                    <div className="grid gap-4 sm:grid-cols-[minmax(0,1.25fr)_minmax(0,0.7fr)_minmax(0,1.1fr)]">
                        <Field>
                            <FieldLabel htmlFor="template_name">
                                {t('Name')}
                            </FieldLabel>
                            <Input
                                id="template_name"
                                value={draft.name}
                                onChange={(e) =>
                                    set('name', toMetaName(e.target.value))
                                }
                                className="font-mono text-[13px]"
                                spellCheck={false}
                                autoComplete="off"
                                aria-invalid={Boolean(errors.name)}
                                disabled={locked}
                                placeholder="order_confirmation"
                                maxLength={120}
                            />
                            {!locked && !errors.name && (
                                <FieldDescription className="text-xs">
                                    {t('Lowercase letters, numbers and _ only')}
                                </FieldDescription>
                            )}
                            <FieldError errors={[{ message: errors.name }]} />
                        </Field>
                        <Field>
                            <FieldLabel htmlFor="template_language">
                                {t('Language')}
                            </FieldLabel>
                            <Select
                                value={draft.language}
                                onValueChange={(v) =>
                                    set(
                                        'language',
                                        v as WhatsAppTemplateLanguage,
                                    )
                                }
                                disabled={locked}
                            >
                                <SelectTrigger
                                    id="template_language"
                                    className="w-full"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {Object.entries(templateLanguages).map(
                                        ([code, label]) => (
                                            <SelectItem key={code} value={code}>
                                                {label}
                                            </SelectItem>
                                        ),
                                    )}
                                    {!(draft.language in templateLanguages) && (
                                        <SelectItem value={draft.language}>
                                            {draft.language}
                                        </SelectItem>
                                    )}
                                </SelectContent>
                            </Select>
                            <FieldError
                                errors={[{ message: errors.language }]}
                            />
                        </Field>
                        <Field>
                            <FieldLabel htmlFor="template_category">
                                {t('Category')}
                            </FieldLabel>
                            <Select
                                value={draft.category}
                                onValueChange={(v) =>
                                    set(
                                        'category',
                                        v as WhatsAppTemplateCategory,
                                    )
                                }
                            >
                                <SelectTrigger
                                    id="template_category"
                                    className="w-full"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="utility">
                                        {t('Utility')} · {t('Order updates')}
                                    </SelectItem>
                                    <SelectItem value="marketing">
                                        {t('Marketing')} ·{' '}
                                        {t('Offers, cross-sell')}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            <FieldError
                                errors={[{ message: errors.category }]}
                            />
                        </Field>
                    </div>

                    <Field>
                        <div className="flex items-baseline justify-between">
                            <FieldLabel htmlFor="template_header">
                                {t('Header')}{' '}
                                <span className="font-normal text-muted-foreground">
                                    ({t('optional')})
                                </span>
                            </FieldLabel>
                            <Counter value={draft.header_text} max={60} />
                        </div>
                        <Input
                            id="template_header"
                            dir="auto"
                            value={draft.header_text}
                            onChange={(e) => set('header_text', e.target.value)}
                            maxLength={60}
                            placeholder={t('Order confirmation')}
                        />
                        <FieldError
                            errors={[{ message: errors.header_text }]}
                        />
                    </Field>

                    <Field>
                        <div className="flex items-baseline justify-between">
                            <FieldLabel htmlFor="template_body">
                                {t('Message')}
                            </FieldLabel>
                            <Counter value={draft.body} max={1024} />
                        </div>
                        <Textarea
                            id="template_body"
                            value={draft.body}
                            onChange={(e) => set('body', e.target.value)}
                            rows={6}
                            maxLength={1024}
                            dir={isRtl(draft.language) ? 'rtl' : 'ltr'}
                            aria-invalid={Boolean(errors.body)}
                            placeholder={t(
                                'Hello {{customer_name}}, thank you for your order {{order_reference}}…',
                            )}
                        />
                        <div className="flex flex-wrap gap-1.5">
                            {variables.map((name) => (
                                <Button
                                    key={name}
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    className="h-7 rounded-full px-2.5 font-mono text-[11px]"
                                    onClick={() => insertVariable(name)}
                                >
                                    {`{{${name}}}`}
                                </Button>
                            ))}
                        </div>
                        <FieldDescription>
                            {t(
                                'Click a variable to insert it; the order fills it in when sending.',
                            )}
                        </FieldDescription>
                        <FieldError errors={[{ message: errors.body }]} />
                    </Field>

                    <Field>
                        <div className="flex items-baseline justify-between">
                            <FieldLabel htmlFor="template_footer">
                                {t('Footer')}{' '}
                                <span className="font-normal text-muted-foreground">
                                    ({t('optional')})
                                </span>
                            </FieldLabel>
                            <Counter value={draft.footer} max={60} />
                        </div>
                        <Input
                            id="template_footer"
                            dir="auto"
                            value={draft.footer}
                            onChange={(e) => set('footer', e.target.value)}
                            maxLength={60}
                            placeholder={t('Cash on delivery')}
                        />
                        <FieldError errors={[{ message: errors.footer }]} />
                    </Field>

                    <Field>
                        <FieldLabel>
                            {t('Quick-reply buttons')}{' '}
                            <span className="font-normal text-muted-foreground">
                                ({t('optional')})
                            </span>
                        </FieldLabel>
                        {draft.buttons.length === 0 ? (
                            <FieldDescription>
                                {t(
                                    'Up to 3. A confirmation template needs Confirm, Edit and Cancel so a tap can update the order.',
                                )}
                            </FieldDescription>
                        ) : (
                            <div className="space-y-2">
                                {draft.buttons.map((button, index) => (
                                    <div
                                        key={index}
                                        className="grid grid-cols-[minmax(0,1fr)_auto] gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]"
                                    >
                                        <Input
                                            value={button.text}
                                            onChange={(e) =>
                                                set(
                                                    'buttons',
                                                    draft.buttons.map((b, i) =>
                                                        i === index
                                                            ? {
                                                                  ...b,
                                                                  text: e.target
                                                                      .value,
                                                              }
                                                            : b,
                                                    ),
                                                )
                                            }
                                            maxLength={25}
                                            dir="auto"
                                            aria-invalid={Boolean(
                                                errors[`buttons.${index}.text`],
                                            )}
                                            placeholder={t('Button label')}
                                            aria-label={t('Button :n label', {
                                                n: index + 1,
                                            })}
                                        />
                                        <Select
                                            value={button.payload ?? 'other'}
                                            onValueChange={(v) =>
                                                set(
                                                    'buttons',
                                                    draft.buttons.map((b, i) =>
                                                        i === index
                                                            ? {
                                                                  ...b,
                                                                  payload:
                                                                      v ===
                                                                      'other'
                                                                          ? null
                                                                          : v,
                                                              }
                                                            : b,
                                                    ),
                                                )
                                            }
                                        >
                                            <SelectTrigger
                                                className="w-full max-sm:order-last"
                                                aria-label={t(
                                                    'Button :n action',
                                                    { n: index + 1 },
                                                )}
                                            >
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {Object.entries(
                                                    buttonActions,
                                                ).map(([payload, label]) => (
                                                    <SelectItem
                                                        key={payload}
                                                        value={payload}
                                                    >
                                                        {t(label)}
                                                    </SelectItem>
                                                ))}
                                                <SelectItem value="other">
                                                    {t('No action')}
                                                </SelectItem>
                                            </SelectContent>
                                        </Select>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            aria-label={t('Remove button')}
                                            onClick={() =>
                                                set(
                                                    'buttons',
                                                    draft.buttons.filter(
                                                        (_, i) => i !== index,
                                                    ),
                                                )
                                            }
                                        >
                                            <X className="size-4" />
                                        </Button>
                                    </div>
                                ))}
                            </div>
                        )}
                        {draft.buttons.length < 3 && (
                            <Button
                                type="button"
                                variant="outline"
                                className="border-dashed"
                                onClick={addButton}
                            >
                                <Plus />
                                {t('Add button')}
                            </Button>
                        )}
                        <FieldError
                            errors={[
                                errors.buttons,
                                errors['buttons.0.text'],
                                errors['buttons.1.text'],
                                errors['buttons.2.text'],
                            ]
                                .filter(Boolean)
                                .slice(0, 1)
                                .map((message) => ({ message }))}
                        />
                    </Field>
                </div>

                <div className="max-lg:order-first lg:sticky lg:top-0 lg:self-start">
                    <TemplatePreview
                        headerText={draft.header_text}
                        body={draft.body}
                        footer={draft.footer}
                        buttons={draft.buttons}
                        values={sample}
                        rtl={isRtl(draft.language)}
                        highlight
                    />
                </div>
            </div>

            {errors.submit && (
                <FieldError
                    className="border-t px-5 py-3"
                    errors={[{ message: errors.submit }]}
                />
            )}

            <DialogFooter className="mx-0 mb-0 gap-2 px-5 py-3 sm:justify-between">
                <Button
                    type="button"
                    variant="ghost"
                    onClick={() => onOpenChange(false)}
                >
                    {t('Cancel')}
                </Button>
                <div className="flex gap-2 max-sm:flex-col-reverse">
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => send(false)}
                        disabled={processing !== null}
                    >
                        {processing === 'save' && (
                            <Spinner className="size-4" />
                        )}
                        {t('Save draft')}
                    </Button>
                    <Button
                        type="button"
                        onClick={() => send(true)}
                        disabled={processing !== null}
                    >
                        {processing === 'submit' ? <Spinner /> : <Send />}
                        {locked ? t('Save and resubmit') : t('Submit to Meta')}
                    </Button>
                </div>
            </DialogFooter>
        </DialogContent>
    );
}
