import { router } from '@inertiajs/react';
import { BotMessageSquare } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/hooks/use-translation';
import { update as updateAccount } from '@/routes/whatsapp/accounts';
import type { WhatsAppAccount, WhatsAppTemplate } from '@/types';

const NONE = '__none__';

/**
 * Auto-confirmation (UC-W3): on/off, which approved template asks the
 * customer, and which (optional) one thanks them after a Confirm tap.
 * Only approved templates are offered, since nothing else can be sent.
 */
export function AutoConfirmationCard({
    account,
    templates,
}: {
    account: WhatsAppAccount;
    templates: WhatsAppTemplate[];
}) {
    const { t } = useTranslation();
    const [enabled, setEnabled] = useState(account.auto_confirmation_enabled);
    const [confirmationId, setConfirmationId] = useState(
        account.confirmation_template_id
            ? String(account.confirmation_template_id)
            : NONE,
    );
    const [thankYouId, setThankYouId] = useState(
        account.thank_you_template_id
            ? String(account.thank_you_template_id)
            : NONE,
    );
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const approved = templates.filter((tpl) => tpl.status === 'approved');
    const withButtons = approved.filter((tpl) =>
        (tpl.buttons ?? []).some((b) => b.payload === 'confirm'),
    );
    const chosen = approved.find((tpl) => String(tpl.id) === confirmationId);
    const chosenLacksButtons = chosen && !withButtons.includes(chosen);

    const dirty =
        enabled !== account.auto_confirmation_enabled ||
        confirmationId !==
            (account.confirmation_template_id
                ? String(account.confirmation_template_id)
                : NONE) ||
        thankYouId !==
            (account.thank_you_template_id
                ? String(account.thank_you_template_id)
                : NONE);

    const save = () => {
        setProcessing(true);
        setErrors({});
        router.patch(
            updateAccount(account.id).url,
            {
                auto_confirmation_enabled: enabled,
                confirmation_template_id:
                    confirmationId === NONE ? null : Number(confirmationId),
                thank_you_template_id:
                    thankYouId === NONE ? null : Number(thankYouId),
            },
            {
                preserveScroll: true,
                onError: (e) => setErrors(e as Record<string, string>),
                onFinish: () => setProcessing(false),
            },
        );
    };

    return (
        <Card>
            <CardHeader>
                <div className="flex items-start justify-between gap-4">
                    <div className="space-y-1.5">
                        <CardTitle className="flex items-center gap-2">
                            <BotMessageSquare className="size-5 text-muted-foreground" />
                            {t('Auto-confirmation')}
                        </CardTitle>
                        <CardDescription>
                            {t(
                                'Every new order messages the customer with Confirm, Edit and Cancel buttons. A tap updates the order; no reply leaves it in the normal queue.',
                            )}
                        </CardDescription>
                    </div>
                    <Switch
                        checked={enabled}
                        onCheckedChange={setEnabled}
                        aria-label={t('Auto-confirmation')}
                        disabled={approved.length === 0}
                    />
                </div>
            </CardHeader>
            <CardContent className="grid gap-6 sm:grid-cols-2">
                <Field>
                    <FieldLabel htmlFor="confirmation_template">
                        {t('Confirmation template')}
                    </FieldLabel>
                    <Select
                        value={confirmationId}
                        onValueChange={setConfirmationId}
                    >
                        <SelectTrigger
                            id="confirmation_template"
                            className="w-full"
                        >
                            <SelectValue placeholder={t('Choose a template')} />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={NONE}>{t('None')}</SelectItem>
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
                    <FieldDescription>
                        {approved.length === 0
                            ? t(
                                  'Submit a template and wait for Meta to approve it first.',
                              )
                            : chosenLacksButtons
                              ? t(
                                    'This template has no Confirm button: customers will not be able to answer with a tap.',
                                )
                              : t(
                                    'Sent the moment an order arrives, with the order details filled in.',
                                )}
                    </FieldDescription>
                    <FieldError
                        errors={[{ message: errors.confirmation_template_id }]}
                    />
                </Field>
                <Field>
                    <FieldLabel htmlFor="thank_you_template">
                        {t('Thank-you template')}{' '}
                        <span className="font-normal text-muted-foreground">
                            ({t('optional')})
                        </span>
                    </FieldLabel>
                    <Select value={thankYouId} onValueChange={setThankYouId}>
                        <SelectTrigger
                            id="thank_you_template"
                            className="w-full"
                        >
                            <SelectValue placeholder={t('None')} />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={NONE}>{t('None')}</SelectItem>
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
                    <FieldDescription>
                        {t('Sent right after the customer taps Confirm.')}
                    </FieldDescription>
                    <FieldError
                        errors={[{ message: errors.thank_you_template_id }]}
                    />
                </Field>
            </CardContent>
            <CardFooter className="justify-between gap-3 border-t">
                <p className="text-xs text-muted-foreground">
                    {enabled && confirmationId === NONE
                        ? t('Pick a confirmation template to switch this on.')
                        : enabled
                          ? t('On: new orders are messaged automatically.')
                          : t('Off: agents call every order as before.')}
                </p>
                <Button
                    type="button"
                    onClick={save}
                    disabled={
                        !dirty ||
                        processing ||
                        (enabled && confirmationId === NONE)
                    }
                >
                    {processing && <Spinner className="size-4" />}
                    {t('Save')}
                </Button>
            </CardFooter>
        </Card>
    );
}
