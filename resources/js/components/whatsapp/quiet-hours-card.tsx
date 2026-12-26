import { router } from '@inertiajs/react';
import { MoonStar } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/hooks/use-translation';
import { quietHours } from '@/routes/whatsapp/accounts';
import type { WhatsAppAccount } from '@/types';

/** When automations hold their messages (PRD 13.6). */
export function QuietHoursCard({ account }: { account: WhatsAppAccount }) {
    const { t } = useTranslation();
    const saved = {
        on: account.quiet_start !== null,
        start: account.quiet_start ?? '22:00',
        end: account.quiet_end ?? '08:00',
    };
    const [on, setOn] = useState(saved.on);
    const [start, setStart] = useState(saved.start);
    const [end, setEnd] = useState(saved.end);
    const [processing, setProcessing] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const dirty =
        on !== saved.on || (on && (start !== saved.start || end !== saved.end));

    const save = () => {
        setProcessing(true);
        setErrors({});
        router.put(
            quietHours(account.id).url,
            { quiet_start: on ? start : null, quiet_end: on ? end : null },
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
                            <MoonStar className="size-5 text-muted-foreground" />
                            {t('Quiet hours')}
                        </CardTitle>
                        <CardDescription>
                            {t(
                                'Automations hold their messages during these hours and send them right after. The confirmation of a new order still goes out at once.',
                            )}
                        </CardDescription>
                    </div>
                    <Switch
                        checked={on}
                        onCheckedChange={(checked: boolean) => setOn(checked)}
                        aria-label={t('Quiet hours')}
                    />
                </div>
            </CardHeader>
            {(on || dirty) && (
                <CardContent className="flex flex-wrap items-end gap-3">
                    {on && (
                        <>
                            <Field className="w-32">
                                <FieldLabel htmlFor="quiet_start">
                                    {t('Begins')}
                                </FieldLabel>
                                <Input
                                    id="quiet_start"
                                    type="time"
                                    value={start}
                                    onChange={(e) => setStart(e.target.value)}
                                />
                            </Field>
                            <Field className="w-32">
                                <FieldLabel htmlFor="quiet_end">
                                    {t('Ends')}
                                </FieldLabel>
                                <Input
                                    id="quiet_end"
                                    type="time"
                                    value={end}
                                    onChange={(e) => setEnd(e.target.value)}
                                />
                            </Field>
                        </>
                    )}
                    <Button
                        type="button"
                        onClick={save}
                        disabled={processing || !dirty}
                    >
                        {processing && <Spinner className="size-4" />}
                        {t('Save')}
                    </Button>
                    <FieldError
                        className="w-full"
                        errors={[
                            { message: errors.quiet_start },
                            { message: errors.quiet_end },
                        ]}
                    />
                </CardContent>
            )}
        </Card>
    );
}
