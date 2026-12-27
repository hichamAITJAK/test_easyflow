import { Link, router } from '@inertiajs/react';
import { Send } from 'lucide-react';
import { useState } from 'react';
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
import { TemplatePreview } from '@/components/whatsapp/template-preview';
import { useTranslation } from '@/hooks/use-translation';
import { isRtl } from '@/lib/whatsapp-template';
import { test as sendTest } from '@/routes/whatsapp/accounts';
import { index as templatesIndex } from '@/routes/whatsapp/templates';
import type { WhatsAppNumber } from '@/types';

/** One approved template to the user's own phone, to see it arrive. */
export function TestMessageDialog({
    number,
    templateId,
    sample,
    onClose,
}: {
    number: WhatsAppNumber;
    templateId?: number;
    sample: Record<string, string>;
    onClose: () => void;
}) {
    const { t } = useTranslation();
    const templates = number.approved_templates;
    const [phone, setPhone] = useState('');
    const [chosen, setChosen] = useState(
        String(templateId ?? templates[0]?.id ?? ''),
    );
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [sending, setSending] = useState(false);
    const template = templates.find((tpl) => String(tpl.id) === chosen);

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        setErrors({});
        router.post(
            sendTest(number.id).url,
            { phone: phone.trim(), template_id: Number(chosen) },
            {
                preserveScroll: true,
                onStart: () => setSending(true),
                onFinish: () => setSending(false),
                onError: (e) => setErrors(e as Record<string, string>),
                onSuccess: onClose,
            },
        );
    };

    return (
        <Dialog open onOpenChange={onClose}>
            <DialogContent className="max-h-[calc(100dvh-2rem)] overflow-y-auto">
                <form onSubmit={submit} className="space-y-5">
                    <DialogHeader>
                        <DialogTitle>{t('Send a test message')}</DialogTitle>
                        <DialogDescription>
                            {t(
                                'From :number to your own phone, to check it arrives. Meta charges it like any other message.',
                                { number: number.display_phone_number ?? '' },
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    {template ? (
                        <>
                            <Field
                                data-invalid={
                                    Boolean(errors.phone) || undefined
                                }
                            >
                                <FieldLabel htmlFor="test_phone">
                                    {t('Send to')}
                                </FieldLabel>
                                <Input
                                    id="test_phone"
                                    type="tel"
                                    autoComplete="tel"
                                    placeholder="06 12 34 56 78"
                                    required
                                    value={phone}
                                    onChange={(e) => setPhone(e.target.value)}
                                    aria-invalid={
                                        Boolean(errors.phone) || undefined
                                    }
                                />
                                <FieldError
                                    errors={[{ message: errors.phone }]}
                                />
                            </Field>
                            <Field>
                                <FieldLabel htmlFor="test_template">
                                    {t('Template')}
                                </FieldLabel>
                                <Select
                                    value={chosen}
                                    onValueChange={setChosen}
                                >
                                    <SelectTrigger
                                        id="test_template"
                                        className="w-full"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {templates.map((tpl) => (
                                            <SelectItem
                                                key={tpl.id}
                                                value={String(tpl.id)}
                                            >
                                                {tpl.name}{' '}
                                                <span className="text-muted-foreground uppercase">
                                                    · {tpl.language}
                                                </span>
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <FieldDescription>
                                    {t(
                                        'Its buttons do nothing here: a tap never changes an order.',
                                    )}
                                </FieldDescription>
                                <FieldError
                                    errors={[{ message: errors.template_id }]}
                                />
                            </Field>
                            <TemplatePreview
                                headerText={template.header_text}
                                body={template.body}
                                footer={template.footer}
                                buttons={template.buttons}
                                values={sample}
                                rtl={isRtl(template.language)}
                            />
                        </>
                    ) : (
                        <p className="rounded-lg bg-warning/15 px-3 py-2.5 text-sm">
                            {t(
                                'This number has no approved template yet. Submit one to Meta first.',
                            )}
                        </p>
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={onClose}
                        >
                            {t('Cancel')}
                        </Button>
                        {template ? (
                            <Button type="submit" disabled={sending}>
                                {sending ? <Spinner /> : <Send />}
                                {t('Send the test')}
                            </Button>
                        ) : (
                            <Button asChild>
                                <Link
                                    href={templatesIndex({
                                        query: { account: number.id },
                                    })}
                                >
                                    {t('See templates')}
                                </Link>
                            </Button>
                        )}
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
