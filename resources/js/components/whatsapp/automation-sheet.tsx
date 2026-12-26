import { router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { MultiCombobox } from '@/components/ui/multi-combobox';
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
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { store as storeAutomation } from '@/routes/whatsapp/automations';
import type { WhatsAppAutomationTrigger, WhatsAppTemplate } from '@/types';

/**
 * The quick form (PRD 13.6): when → for which stores → send which
 * template. It writes the graph the canvas opens, where it is edited
 * from then on.
 */
type SheetProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    templates: WhatsAppTemplate[];
    stores: { id: number; name: string }[];
    triggers: { value: WhatsAppAutomationTrigger; label: string }[];
    /** The number a new automation belongs to. */
    accountId: number;
};

export function AutomationSheet({ open, onOpenChange, ...rest }: SheetProps) {
    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            {/* Mounted per opening, so the form always starts empty. */}
            {open && <AutomationForm onOpenChange={onOpenChange} {...rest} />}
        </Sheet>
    );
}

function AutomationForm({
    onOpenChange,
    templates,
    stores,
    triggers,
    accountId,
}: Omit<SheetProps, 'open'>) {
    const { t } = useTranslation();
    const [name, setName] = useState('');
    const [trigger, setTrigger] =
        useState<WhatsAppAutomationTrigger>('order_created');
    const [templateId, setTemplateId] = useState('');
    const [storeIds, setStoreIds] = useState<string[]>([]);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);

    const approved = templates.filter((tpl) => tpl.status === 'approved');

    const triggerLabel =
        triggers.find((tr) => tr.value === trigger)?.label ?? trigger;
    const templateName = approved.find(
        (tpl) => String(tpl.id) === templateId,
    )?.name;

    const submit = (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        setProcessing(true);
        setErrors({});

        const payload = {
            name: name.trim() || `${t(triggerLabel)} → ${templateName ?? ''}`,
            trigger,
            template_id: Number(templateId),
            store_ids: storeIds.map(Number),
        };
        const options = {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
            onError: (e: Record<string, string>) => setErrors(e),
            onFinish: () => setProcessing(false),
        };

        router.post(
            storeAutomation().url,
            { ...payload, whatsapp_account_id: accountId },
            options,
        );
    };

    return (
        <SheetContent className="flex w-full flex-col sm:max-w-md">
            <SheetHeader>
                <SheetTitle>{t('New automation')}</SheetTitle>
                <SheetDescription>
                    {t(
                        'When something happens to an order, send the customer a template.',
                    )}
                </SheetDescription>
            </SheetHeader>

            <form
                id="automation-form"
                onSubmit={submit}
                className="flex-1 space-y-6 overflow-y-auto px-4"
            >
                <Field>
                    <FieldLabel htmlFor="automation_trigger">
                        {t('When')}
                    </FieldLabel>
                    <Select
                        value={trigger}
                        onValueChange={(v) =>
                            setTrigger(v as WhatsAppAutomationTrigger)
                        }
                    >
                        <SelectTrigger
                            id="automation_trigger"
                            className="w-full"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {triggers.map((tr) => (
                                <SelectItem key={tr.value} value={tr.value}>
                                    {t(tr.label)}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <FieldError errors={[{ message: errors.trigger }]} />
                </Field>

                <Field>
                    <FieldLabel htmlFor="automation_stores">
                        {t('For orders from')}
                    </FieldLabel>
                    <MultiCombobox
                        options={stores.map((s) => ({
                            value: String(s.id),
                            label: s.name,
                        }))}
                        value={storeIds}
                        onChange={setStoreIds}
                        placeholder={t('All stores')}
                    />
                    <FieldDescription>
                        {t('Leave empty to run for every store.')}
                    </FieldDescription>
                    <FieldError errors={[{ message: errors.store_ids }]} />
                </Field>

                <Field>
                    <FieldLabel htmlFor="automation_template">
                        {t('Send')}
                    </FieldLabel>
                    <Select value={templateId} onValueChange={setTemplateId}>
                        <SelectTrigger
                            id="automation_template"
                            className="w-full"
                        >
                            <SelectValue
                                placeholder={t('Choose an approved template')}
                            />
                        </SelectTrigger>
                        <SelectContent>
                            {approved.map((tpl) => (
                                <SelectItem key={tpl.id} value={String(tpl.id)}>
                                    {tpl.name}{' '}
                                    <span className="text-muted-foreground">
                                        · {tpl.language.toUpperCase()}
                                    </span>
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    {approved.length === 0 && (
                        <FieldDescription>
                            {t(
                                'No approved template yet. Submit one and come back once Meta approves it.',
                            )}
                        </FieldDescription>
                    )}
                    <FieldError errors={[{ message: errors.template_id }]} />
                </Field>

                <Field>
                    <FieldLabel htmlFor="automation_name">
                        {t('Name')}{' '}
                        <span className="font-normal text-muted-foreground">
                            ({t('optional')})
                        </span>
                    </FieldLabel>
                    <Input
                        id="automation_name"
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        placeholder={`${t(triggerLabel)} → ${templateName ?? t('template')}`}
                        maxLength={120}
                    />
                    <FieldError errors={[{ message: errors.name }]} />
                </Field>
            </form>

            <SheetFooter className="flex-row justify-end gap-2">
                <Button
                    type="button"
                    variant="ghost"
                    onClick={() => onOpenChange(false)}
                >
                    {t('Cancel')}
                </Button>
                <Button
                    type="submit"
                    form="automation-form"
                    disabled={processing || !templateId}
                >
                    {processing && <Spinner className="size-4" />}
                    {t('Create automation')}
                </Button>
            </SheetFooter>
        </SheetContent>
    );
}
