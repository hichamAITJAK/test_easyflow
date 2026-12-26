import { Head, Link, router } from '@inertiajs/react';
import { ArrowLeft, Check } from 'lucide-react';
import { useState } from 'react';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Spinner } from '@/components/ui/spinner';
import { AudienceStep } from '@/components/whatsapp/campaign/audience-step';
import { AudienceSummary } from '@/components/whatsapp/campaign/audience-summary';
import { MessageStep } from '@/components/whatsapp/campaign/message-step';
import { ScheduleStep } from '@/components/whatsapp/campaign/schedule-step';
import { TemplatePreview } from '@/components/whatsapp/template-preview';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import { formatDateTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import {
    defaultRule,
    formatCount,
    previewValues,
    templateVariables,
    useAudienceCount,
} from '@/lib/whatsapp-campaign';
import {
    index as campaignsIndex,
    store as storeCampaign,
    update as updateCampaign,
} from '@/routes/whatsapp/campaigns';
import type {
    WhatsAppAccount,
    WhatsAppAccountSummary,
    WhatsAppAudienceFilters,
    WhatsAppCampaignDraft,
    WhatsAppCapacity,
    WhatsAppTemplate,
    WhatsAppVariableRule,
} from '@/types';

const steps = ['Message', 'Audience', 'Schedule'] as const;

type Props = {
    account: WhatsAppAccount;
    accounts: WhatsAppAccountSummary[];
    campaign: WhatsAppCampaignDraft | null;
    templates: WhatsAppTemplate[];
    sample: Record<string, string>;
    businessName: string;
    stores: { id: number; name: string }[];
    cities: string[];
    capacity: WhatsAppCapacity;
};

/** The three-step campaign wizard (PRD 13.7, UC-W5). */
export default function CampaignWizard({
    account,
    accounts,
    campaign,
    templates,
    sample,
    businessName,
    stores,
    cities,
    capacity,
}: Props) {
    const { t } = useTranslation();

    // Rules for exactly the variables this template has, keeping what was
    // already filled in for the ones it shares.
    const rulesFor = (
        template: WhatsAppTemplate | null,
        current: Record<string, WhatsAppVariableRule>,
    ) =>
        template
            ? Object.fromEntries(
                  templateVariables(template).map((name) => [
                      name,
                      current[name] ??
                          defaultRule(name, template, businessName),
                  ]),
              )
            : {};

    const [step, setStep] = useState(0);
    const [name, setName] = useState(campaign?.name ?? '');
    const [templateId, setTemplateId] = useState(campaign?.template_id ?? null);
    const template = templates.find((item) => item.id === templateId) ?? null;
    const [variables, setVariables] = useState(() =>
        rulesFor(template, campaign?.variables ?? {}),
    );
    const [audienceType, setAudienceType] = useState(
        campaign?.audience_type ?? 'customers',
    );
    const [filters, setFilters] = useState<WhatsAppAudienceFilters>({
        last_order: 'any',
        days: 90,
        ...campaign?.audience,
    });
    const [file, setFile] = useState<File | null>(null);
    const [when, setWhen] = useState<'now' | 'later'>(
        campaign?.scheduled_local ? 'later' : 'now',
    );
    const [date, setDate] = useState(
        campaign?.scheduled_local?.slice(0, 10) ?? '',
    );
    const [time, setTime] = useState(
        campaign?.scheduled_local?.slice(11) ?? '10:00',
    );
    const [quiet, setQuiet] = useState(campaign?.respect_quiet_hours ?? true);

    const [tried, setTried] = useState<number[]>([]);
    const [serverErrors, setServerErrors] = useState<Record<string, string>>(
        {},
    );
    const [processing, setProcessing] = useState<'draft' | 'launch' | null>(
        null,
    );
    const [confirming, setConfirming] = useState(false);

    const count = useAudienceCount(audienceType, filters, file);
    const savedListSize =
        campaign?.audience_type === 'file' && !file
            ? campaign.recipients_count
            : 0;
    const recipients =
        audienceType === 'file' && !file
            ? savedListSize || null
            : (count.counts?.recipients ?? null);

    // What each step still misses, by field.
    const problems: Record<string, string>[] = [
        {
            ...(name.trim() ? {} : { name: t('Give it a name.') }),
            ...(template ? {} : { template_id: t('Choose a template.') }),
            ...Object.fromEntries(
                Object.entries(variables)
                    .filter(([, rule]) => !rule.text.trim())
                    .map(([variable]) => [
                        `variables.${variable}.text`,
                        t('Fill this in: Meta refuses an empty value.'),
                    ]),
            ),
        },
        audienceType === 'file' && !file && !savedListSize
            ? { file: t('Upload a CSV file.') }
            : count.error
              ? { audience: t(count.error) }
              : recipients === 0 && !count.loading
                ? {
                      audience: t(
                          'This audience is empty. Widen the filters or upload a list.',
                      ),
                  }
                : {},
        when === 'later' && (!date || !time)
            ? { scheduled_at: t('Choose a date and time.') }
            : {},
    ];
    const ok = (index: number) => Object.keys(problems[index]).length === 0;
    const errorsOf = (index: number) => ({
        ...serverErrors,
        ...(tried.includes(index) ? problems[index] : {}),
    });

    // Forward only through finished steps; back at any time.
    const go = (target: number) => {
        const blocked = steps.findIndex(
            (_, index) => index < target && !ok(index),
        );

        if (blocked === -1) {
            setStep(target);

            return;
        }

        setTried((past) => [...past, blocked]);
        setStep(blocked);
    };

    const save = (action: 'draft' | 'launch') => {
        if (!name.trim()) {
            setTried((past) => [...past, 0]);
            setStep(0);

            return;
        }

        setProcessing(action);
        setServerErrors({});
        router.post(
            campaign ? updateCampaign(campaign.id).url : storeCampaign().url,
            {
                action,
                whatsapp_account_id: account.id,
                name,
                template_id: templateId,
                variables,
                audience_type: audienceType,
                audience: audienceType === 'customers' ? filters : null,
                file: audienceType === 'file' ? file : null,
                respect_quiet_hours: quiet,
                when,
                scheduled_at:
                    when === 'later' && date && time ? `${date}T${time}` : null,
            },
            {
                preserveScroll: true,
                onError: (errors) => {
                    const keys = Object.keys(errors);
                    setServerErrors(errors as Record<string, string>);
                    setStep(
                        keys.some((key) =>
                            /^(name|template_id|variables)/.test(key),
                        )
                            ? 0
                            : keys.some((key) => /^(audience|file)/.test(key))
                              ? 1
                              : 2,
                    );
                },
                onFinish: () => setProcessing(null),
            },
        );
    };

    const launch = () => {
        if (steps.every((_, index) => ok(index)) && recipients) {
            setConfirming(true);
        } else {
            setTried([0, 1, 2]);
            setStep(
                Math.max(
                    0,
                    steps.findIndex((_, index) => !ok(index)),
                ),
            );
        }
    };

    const values = previewValues(variables, sample);
    const current = errorsOf(step);

    return (
        <WhatsAppLayout account={account} accounts={campaign ? [] : accounts}>
            <Head title={campaign ? campaign.name : t('New campaign')} />

            <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="flex items-center gap-2">
                    <Button
                        asChild
                        variant="ghost"
                        size="icon"
                        aria-label={t('Back to campaigns')}
                    >
                        <Link
                            href={campaignsIndex({
                                query: { account: account.id },
                            })}
                        >
                            <ArrowLeft className="size-4" />
                        </Link>
                    </Button>
                    <h1 className="text-lg font-semibold">
                        {campaign ? t('Edit campaign') : t('New campaign')}
                    </h1>
                </div>
                <Button
                    type="button"
                    variant="outline"
                    disabled={processing !== null}
                    onClick={() => save('draft')}
                >
                    {processing === 'draft' && <Spinner className="size-4" />}
                    {t('Save as draft')}
                </Button>
            </div>

            <ol
                className="flex flex-wrap gap-x-6 gap-y-2"
                aria-label={t('Steps')}
            >
                {steps.map((label, index) => {
                    const done = index < step && ok(index);

                    return (
                        <li key={label}>
                            <button
                                type="button"
                                onClick={() => go(index)}
                                aria-current={
                                    index === step ? 'step' : undefined
                                }
                                className={cn(
                                    'flex items-center gap-2 rounded-md py-1 text-sm font-medium outline-none focus-visible:ring-3 focus-visible:ring-ring/50',
                                    index === step
                                        ? 'text-foreground'
                                        : 'text-muted-foreground hover:text-foreground',
                                )}
                            >
                                <span
                                    className={cn(
                                        'flex size-6 items-center justify-center rounded-full border text-xs tabular-nums',
                                        index === step &&
                                            'border-primary bg-primary text-primary-foreground',
                                        done && 'border-primary text-primary',
                                    )}
                                >
                                    {done ? (
                                        <Check className="size-3.5" />
                                    ) : (
                                        index + 1
                                    )}
                                </span>
                                {t(label)}
                            </button>
                        </li>
                    );
                })}
            </ol>

            <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_340px]">
                <Card>
                    <CardHeader>
                        <CardTitle>
                            {
                                [
                                    t('What they will read'),
                                    t('Who receives it'),
                                    t('When it leaves'),
                                ][step]
                            }
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        {step === 0 && (
                            <MessageStep
                                name={name}
                                onName={setName}
                                template={template}
                                templates={templates}
                                onTemplate={(next) => {
                                    setTemplateId(next.id);
                                    setVariables(rulesFor(next, variables));
                                }}
                                variables={variables}
                                onVariable={(variable, rule) =>
                                    setVariables({
                                        ...variables,
                                        [variable]: rule,
                                    })
                                }
                                errors={current}
                            />
                        )}
                        {step === 1 && (
                            <AudienceStep
                                type={audienceType}
                                onType={(type) => {
                                    setAudienceType(type);
                                    setFile(null);
                                }}
                                filters={filters}
                                onFilters={setFilters}
                                savedListSize={savedListSize}
                                onFile={setFile}
                                stores={stores}
                                cities={cities}
                                error={
                                    (count.error ? t(count.error) : null) ??
                                    current.audience ??
                                    current.file ??
                                    null
                                }
                            />
                        )}
                        {step === 2 && (
                            <ScheduleStep
                                account={account}
                                when={when}
                                onWhen={setWhen}
                                date={date}
                                onDate={setDate}
                                time={time}
                                onTime={setTime}
                                quiet={quiet}
                                onQuiet={setQuiet}
                                error={current.scheduled_at}
                            />
                        )}
                    </CardContent>
                    <CardFooter className="justify-between gap-2">
                        <Button
                            type="button"
                            variant="ghost"
                            className={cn(step === 0 && 'invisible')}
                            onClick={() => go(step - 1)}
                        >
                            {t('Back')}
                        </Button>
                        {step < 2 ? (
                            <Button type="button" onClick={() => go(step + 1)}>
                                {t('Continue')}
                            </Button>
                        ) : (
                            <Button
                                type="button"
                                disabled={processing !== null || count.loading}
                                onClick={launch}
                            >
                                {processing === 'launch' && (
                                    <Spinner className="size-4" />
                                )}
                                {when === 'now' ? t('Send now') : t('Schedule')}
                            </Button>
                        )}
                    </CardFooter>
                </Card>

                <aside className="space-y-5 lg:sticky lg:top-4">
                    <TemplatePreview
                        headerText={template?.header_text}
                        body={template?.body ?? ''}
                        footer={template?.footer}
                        buttons={template?.buttons}
                        values={values}
                        rtl={template?.language === 'ar'}
                    />
                    <AudienceSummary
                        counts={count.counts}
                        recipients={recipients}
                        loading={count.loading}
                        capacity={capacity}
                        later={when === 'later'}
                    />
                </aside>
            </div>

            <AlertDialog open={confirming} onOpenChange={setConfirming}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {when === 'now'
                                ? t('Send to :count people?', {
                                      count: formatCount(recipients ?? 0),
                                  })
                                : t('Schedule for :count people?', {
                                      count: formatCount(recipients ?? 0),
                                  })}
                        </AlertDialogTitle>
                        <AlertDialogDescription>
                            {when === 'now'
                                ? t(
                                      'Messages leave right away and cannot be taken back. Meta bills you for each one.',
                                  )
                                : t(
                                      'It leaves on :date. Until then you can edit or cancel it. Meta bills you for each message.',
                                      {
                                          date: date
                                              ? formatDateTime(
                                                    `${date}T${time}`,
                                                )
                                              : '',
                                      },
                                  )}
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>{t('Not yet')}</AlertDialogCancel>
                        <AlertDialogAction onClick={() => save('launch')}>
                            {when === 'now' ? t('Send now') : t('Schedule')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </WhatsAppLayout>
    );
}
