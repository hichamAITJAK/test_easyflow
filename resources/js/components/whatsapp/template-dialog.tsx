import { router } from '@inertiajs/react';
import { Plus, X } from 'lucide-react';
import { useMemo, useState } from 'react';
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
    const bodyLength = draft.body.length;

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

    const payload = useMemo(
        () => ({
            name: draft.name,
            language: draft.language,
            category: draft.category,
            header_type: draft.header_text.trim() ? 'text' : null,
            header_text: draft.header_text.trim() || null,
            body: draft.body,
            footer: draft.footer.trim() || null,
            buttons: draft.buttons
                .filter((b) => b.text.trim())
                .map((b) => ({
                    text: b.text.trim(),
                    payload: b.payload ?? null,
                })),
        }),
        [draft],
    );

    const send = (submit: boolean) => {
        setProcessing(submit ? 'submit' : 'save');
        setErrors({});

        const options = {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
            onError: (e: Record<string, string>) => setErrors(e),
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
        <DialogContent className="max-h-[92vh] overflow-y-auto sm:max-w-4xl">
            <DialogHeader>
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

            <div className="grid gap-6 lg:grid-cols-[1fr_340px]">
                <div className="space-y-5">
                    <div className="grid gap-4 sm:grid-cols-[1fr_120px_150px]">
                        <Field>
                            <FieldLabel htmlFor="template_name">
                                {t('Name')}
                            </FieldLabel>
                            <Input
                                id="template_name"
                                value={draft.name}
                                onChange={(e) => set('name', e.target.value)}
                                disabled={locked}
                                placeholder={t('Order confirmation')}
                                maxLength={120}
                            />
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
                                    <SelectItem value="fr">Français</SelectItem>
                                    <SelectItem value="ar">العربية</SelectItem>
                                    <SelectItem value="en">English</SelectItem>
                                    {!['fr', 'ar', 'en'].includes(
                                        draft.language,
                                    ) && (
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
                                        {t('Utility (order flow)')}
                                    </SelectItem>
                                    <SelectItem value="marketing">
                                        {t('Marketing')}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            <FieldError
                                errors={[{ message: errors.category }]}
                            />
                        </Field>
                    </div>

                    <Field>
                        <FieldLabel htmlFor="template_header">
                            {t('Header')}{' '}
                            <span className="font-normal text-muted-foreground">
                                ({t('optional')})
                            </span>
                        </FieldLabel>
                        <Input
                            id="template_header"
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
                            <span className="text-xs text-muted-foreground tabular-nums">
                                {bodyLength}/1024
                            </span>
                        </div>
                        <Textarea
                            id="template_body"
                            value={draft.body}
                            onChange={(e) => set('body', e.target.value)}
                            rows={6}
                            maxLength={1024}
                            dir={draft.language === 'ar' ? 'rtl' : 'ltr'}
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
                        <FieldLabel htmlFor="template_footer">
                            {t('Footer')}{' '}
                            <span className="font-normal text-muted-foreground">
                                ({t('optional')})
                            </span>
                        </FieldLabel>
                        <Input
                            id="template_footer"
                            value={draft.footer}
                            onChange={(e) => set('footer', e.target.value)}
                            maxLength={60}
                            placeholder={t('Cash on delivery')}
                        />
                        <FieldError errors={[{ message: errors.footer }]} />
                    </Field>

                    <Field>
                        <div className="flex items-center justify-between">
                            <FieldLabel>{t('Quick-reply buttons')}</FieldLabel>
                            {draft.buttons.length < 3 && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={() =>
                                        set('buttons', [
                                            ...draft.buttons,
                                            {
                                                type: 'quick_reply',
                                                text: '',
                                                payload:
                                                    BUTTON_PAYLOADS.find(
                                                        (p) =>
                                                            !draft.buttons.some(
                                                                (b) =>
                                                                    b.payload ===
                                                                    p,
                                                            ),
                                                    ) ?? null,
                                            },
                                        ])
                                    }
                                >
                                    <Plus className="size-4" />
                                    {t('Add button')}
                                </Button>
                            )}
                        </div>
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
                                        className="grid grid-cols-[1fr_150px_auto] gap-2"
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
                        <FieldError errors={[{ message: errors.buttons }]} />
                    </Field>
                </div>

                <div className="lg:sticky lg:top-0 lg:self-start">
                    <TemplatePreview
                        headerText={draft.header_text}
                        body={draft.body}
                        footer={draft.footer}
                        buttons={draft.buttons}
                        values={sample}
                        rtl={draft.language === 'ar'}
                    />
                </div>
            </div>

            <FieldError errors={[{ message: errors.submit }]} />

            <DialogFooter className="gap-2 sm:justify-between">
                <Button
                    type="button"
                    variant="ghost"
                    onClick={() => onOpenChange(false)}
                >
                    {t('Cancel')}
                </Button>
                <div className="flex gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => send(false)}
                        disabled={
                            processing !== null ||
                            !draft.body.trim() ||
                            !draft.name.trim()
                        }
                    >
                        {processing === 'save' && (
                            <Spinner className="size-4" />
                        )}
                        {t('Save draft')}
                    </Button>
                    <Button
                        type="button"
                        onClick={() => send(true)}
                        disabled={
                            processing !== null ||
                            !draft.body.trim() ||
                            !draft.name.trim()
                        }
                    >
                        {processing === 'submit' && (
                            <Spinner className="size-4" />
                        )}
                        {locked ? t('Save and resubmit') : t('Submit to Meta')}
                    </Button>
                </div>
            </DialogFooter>
        </DialogContent>
    );
}
