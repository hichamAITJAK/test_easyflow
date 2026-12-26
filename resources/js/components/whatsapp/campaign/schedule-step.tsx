import { Link } from '@inertiajs/react';
import { DatePicker } from '@/components/ui/date-picker';
import {
    Field,
    FieldContent,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
    FieldTitle,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Switch } from '@/components/ui/switch';
import { useTranslation } from '@/hooks/use-translation';
import { index as automationsIndex } from '@/routes/whatsapp/automations';
import type { WhatsAppAccount } from '@/types';

/** Step 3: when it leaves. */
export function ScheduleStep({
    account,
    when,
    onWhen,
    date,
    onDate,
    time,
    onTime,
    quiet,
    onQuiet,
    error,
}: {
    account: WhatsAppAccount;
    when: 'now' | 'later';
    onWhen: (when: 'now' | 'later') => void;
    date: string;
    onDate: (date: string) => void;
    time: string;
    onTime: (time: string) => void;
    quiet: boolean;
    onQuiet: (quiet: boolean) => void;
    error?: string;
}) {
    const { t } = useTranslation();
    const hasQuietHours = account.quiet_start !== null;

    return (
        <FieldGroup>
            <RadioGroup
                value={when}
                onValueChange={(value: string) =>
                    onWhen(value as 'now' | 'later')
                }
                className="grid gap-3 sm:grid-cols-2"
                aria-label={t('When to send')}
            >
                <FieldLabel htmlFor="when_now">
                    <Field orientation="horizontal">
                        <FieldContent>
                            <FieldTitle>{t('Now')}</FieldTitle>
                            <FieldDescription>
                                {t('The first messages leave within a minute.')}
                            </FieldDescription>
                        </FieldContent>
                        <RadioGroupItem id="when_now" value="now" />
                    </Field>
                </FieldLabel>
                <FieldLabel htmlFor="when_later">
                    <Field orientation="horizontal">
                        <FieldContent>
                            <FieldTitle>{t('Later')}</FieldTitle>
                            <FieldDescription>
                                {t('On the day and time you choose.')}
                            </FieldDescription>
                        </FieldContent>
                        <RadioGroupItem id="when_later" value="later" />
                    </Field>
                </FieldLabel>
            </RadioGroup>

            {when === 'later' && (
                <Field data-invalid={Boolean(error) || undefined}>
                    <FieldLabel htmlFor="scheduled_date">
                        {t('Date and time')}
                    </FieldLabel>
                    <div className="flex flex-wrap gap-2">
                        <DatePicker
                            id="scheduled_date"
                            value={date || undefined}
                            onChange={(value) => onDate(value ?? '')}
                            placeholder={t('Pick a date')}
                            className="w-56"
                        />
                        <Input
                            type="time"
                            value={time}
                            onChange={(e) => onTime(e.target.value)}
                            className="w-32"
                            aria-label={t('Time')}
                        />
                    </div>
                    <FieldDescription>
                        {t(
                            'Morocco time. New customers who match by then are included.',
                        )}
                    </FieldDescription>
                    <FieldError errors={[{ message: error }]} />
                </Field>
            )}

            <Field
                orientation="horizontal"
                data-disabled={!hasQuietHours || undefined}
            >
                <FieldContent>
                    <FieldLabel htmlFor="respect_quiet">
                        {t('Respect quiet hours')}
                    </FieldLabel>
                    <FieldDescription>
                        {hasQuietHours ? (
                            t(
                                'Nothing is sent from :start to :end. The campaign continues right after.',
                                {
                                    start: account.quiet_start ?? '',
                                    end: account.quiet_end ?? '',
                                },
                            )
                        ) : (
                            <>
                                {t('This number has no quiet hours.')}{' '}
                                <Link
                                    href={automationsIndex({
                                        query: { account: account.id },
                                    })}
                                >
                                    {t('Set them')}
                                </Link>
                            </>
                        )}
                    </FieldDescription>
                </FieldContent>
                <Switch
                    id="respect_quiet"
                    checked={hasQuietHours && quiet}
                    disabled={!hasQuietHours}
                    onCheckedChange={(checked: boolean) => onQuiet(checked)}
                />
            </Field>
        </FieldGroup>
    );
}
