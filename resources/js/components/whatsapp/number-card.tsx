import { router } from '@inertiajs/react';
import { Link2, RefreshCw, ShieldCheck, Star, Unlink } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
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
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { MultiCombobox } from '@/components/ui/multi-combobox';
import { Spinner } from '@/components/ui/spinner';
import { ReplaceTokenDialog } from '@/components/whatsapp/replace-token-dialog';
import { useTranslation } from '@/hooks/use-translation';
import { formatDateTime } from '@/lib/format';
import { cn } from '@/lib/utils';
import {
    defaultMethod as makeDefaultAccount,
    stores as assignStores,
    destroy as destroyAccount,
    refresh as refreshAccount,
    store as storeAccount,
} from '@/routes/whatsapp/accounts';
import type { WhatsAppAccount, WhatsAppAutomation } from '@/types';

type SignupConfig = {
    app_id: string | null;
    config_id: string | null;
    api_version: string | null;
    webhook_url: string;
};

type FbSdk = {
    init: (options: Record<string, unknown>) => void;
    login: (
        callback: (response: {
            authResponse?: { code?: string };
            status?: string;
        }) => void,
        options: Record<string, unknown>,
    ) => void;
};

declare global {
    interface Window {
        FB?: FbSdk;
        fbAsyncInit?: () => void;
    }
}

const qualityTone: Record<string, string> = {
    GREEN: 'bg-emerald-500',
    YELLOW: 'bg-[#EFA22C]',
    RED: 'bg-destructive',
};

const tierLabel = (
    tier: string | null,
    limit: number | null,
    t: (s: string, r?: Record<string, string | number>) => string,
) => {
    if (!tier) {
        return t('Tier not reported yet');
    }

    if (limit === null) {
        return t('Unlimited conversations per day');
    }

    return t(':count conversations per day', {
        count: limit.toLocaleString('en-US'),
    });
};

/**
 * The linked number (UC-W1). Linking runs Meta's Embedded Signup in a
 * popup: the SDK gives us a one-time code, the popup posts the WABA and
 * phone number ids, and the server does the exchange. Developers can
 * expand the manual form and paste a System User token instead.
 */
export function NumberCard({
    account,
    automations,
    signup,
    stores = [],
    storeIds = [],
    compact = false,
}: {
    account: WhatsAppAccount | null;
    automations: WhatsAppAutomation[];
    signup: SignupConfig;
    /** The business's stores, for the per-number assignment (Phase 2). */
    stores?: { id: number; name: string }[];
    /** Stores currently sending from this number. */
    storeIds?: number[];
    /** The link form without the three explainer tiles, for "link another number". */
    compact?: boolean;
}) {
    const { t } = useTranslation();
    const [linking, setLinking] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [manualOpen, setManualOpen] = useState(false);
    const [confirmUnlink, setConfirmUnlink] = useState(false);
    const [sdkReady, setSdkReady] = useState(
        () => typeof window !== 'undefined' && Boolean(window.FB),
    );
    const idsRef = useRef<{ waba_id?: string; phone_number_id?: string }>({});
    const [assigned, setAssigned] = useState<string[]>(storeIds.map(String));
    const [savingStores, setSavingStores] = useState(false);

    const canEmbed = Boolean(signup.app_id && signup.config_id);

    // Load the Facebook SDK once, only when a link can happen.
    useEffect(() => {
        if (
            account ||
            !canEmbed ||
            typeof window === 'undefined' ||
            window.FB
        ) {
            return;
        }

        window.fbAsyncInit = () => {
            window.FB?.init({
                appId: signup.app_id,
                autoLogAppEvents: true,
                xfbml: false,
                version: signup.api_version ?? 'v21.0',
            });
            setSdkReady(true);
        };

        const script = document.createElement('script');
        script.src = 'https://connect.facebook.net/en_US/sdk.js';
        script.async = true;
        script.defer = true;
        script.crossOrigin = 'anonymous';
        document.body.appendChild(script);
    }, [account, canEmbed, signup.app_id, signup.api_version]);

    // The signup popup messages the ids it created back to the opener.
    useEffect(() => {
        const onMessage = (event: MessageEvent) => {
            if (
                !event.origin.endsWith('facebook.com') ||
                typeof event.data !== 'string'
            ) {
                return;
            }

            try {
                const data = JSON.parse(event.data) as {
                    type?: string;
                    event?: string;
                    data?: { waba_id?: string; phone_number_id?: string };
                };

                if (data.type === 'WA_EMBEDDED_SIGNUP' && data.data) {
                    idsRef.current = {
                        waba_id: data.data.waba_id,
                        phone_number_id: data.data.phone_number_id,
                    };
                }
            } catch {
                // Not ours.
            }
        };

        window.addEventListener('message', onMessage);

        return () => window.removeEventListener('message', onMessage);
    }, []);

    const submitLink = useCallback((payload: Record<string, string>) => {
        setLinking(true);
        setErrors({});
        router.post(storeAccount().url, payload, {
            preserveScroll: true,
            onError: (e) => setErrors(e as Record<string, string>),
            onFinish: () => setLinking(false),
        });
    }, []);

    const startEmbeddedSignup = () => {
        if (!window.FB) {
            return;
        }

        idsRef.current = {};
        setErrors({});

        window.FB.login(
            (response) => {
                const code = response.authResponse?.code;
                const { waba_id, phone_number_id } = idsRef.current;

                if (!code || !waba_id || !phone_number_id) {
                    setErrors({
                        link: t(
                            'The Meta window closed before the number was shared. Try again.',
                        ),
                    });

                    return;
                }

                submitLink({ code, waba_id, phone_number_id });
            },
            {
                config_id: signup.config_id,
                response_type: 'code',
                override_default_response_type: true,
                extras: {
                    setup: {},
                    featureType: '',
                    sessionInfoVersion: '3',
                },
            },
        );
    };

    const handleManualSubmit = (event: React.FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        submitLink({
            waba_id: String(form.get('waba_id') ?? ''),
            phone_number_id: String(form.get('phone_number_id') ?? ''),
            access_token: String(form.get('access_token') ?? ''),
        });
    };

    if (!account) {
        return (
            <Card>
                <CardHeader>
                    <CardTitle className="flex items-center gap-2">
                        <Link2 className="size-5 text-muted-foreground" />
                        {compact
                            ? t('Link another number')
                            : t('Link your WhatsApp number')}
                    </CardTitle>
                    <CardDescription>
                        {t(
                            'Connect the Meta Business account that owns your number. Meta bills you directly for conversations; EasyFlow adds nothing.',
                        )}
                    </CardDescription>
                </CardHeader>
                <CardContent className="space-y-5">
                    {!compact && (
                        <ul className="grid gap-2 text-sm text-muted-foreground sm:grid-cols-3">
                            <li className="rounded-lg border bg-muted/30 p-3">
                                <span className="block font-medium text-foreground">
                                    {t('A number not on the WhatsApp app')}
                                </span>
                                {t(
                                    'The API takes the number over: it must not be active in WhatsApp or WhatsApp Business on a phone.',
                                )}
                            </li>
                            <li className="rounded-lg border bg-muted/30 p-3">
                                <span className="block font-medium text-foreground">
                                    {t('A card in Meta Business Manager')}
                                </span>
                                {t(
                                    'Around $0.04 per confirmation conversation in Morocco, charged by Meta.',
                                )}
                            </li>
                            <li className="rounded-lg border bg-muted/30 p-3">
                                <span className="block font-medium text-foreground">
                                    {t('250 conversations a day to start')}
                                </span>
                                {t(
                                    'Meta raises the limit as you verify your business and keep quality high.',
                                )}
                            </li>
                        </ul>
                    )}

                    <div className="flex flex-wrap items-center gap-3">
                        <Button
                            type="button"
                            onClick={startEmbeddedSignup}
                            disabled={!canEmbed || !sdkReady || linking}
                        >
                            {linking ? (
                                <Spinner className="size-4" />
                            ) : (
                                <Link2 className="size-4" />
                            )}
                            {t('Continue with Meta')}
                        </Button>
                        {!canEmbed && (
                            <p className="text-sm text-muted-foreground">
                                {t(
                                    'Embedded Signup is not configured on this server yet. Use the manual link below.',
                                )}
                            </p>
                        )}
                    </div>
                    <FieldError errors={[{ message: errors.link }]} />

                    <Collapsible open={manualOpen} onOpenChange={setManualOpen}>
                        <CollapsibleTrigger asChild>
                            <Button
                                type="button"
                                variant="link"
                                className="h-auto p-0 text-sm"
                            >
                                {manualOpen
                                    ? t('Hide the manual link')
                                    : t(
                                          'Link manually with a token (developers)',
                                      )}
                            </Button>
                        </CollapsibleTrigger>
                        <CollapsibleContent>
                            <form
                                onSubmit={handleManualSubmit}
                                className="mt-4 grid gap-4 rounded-lg border p-4 sm:grid-cols-2"
                            >
                                <Field>
                                    <FieldLabel htmlFor="waba_id">
                                        {t('WhatsApp Business Account ID')}
                                    </FieldLabel>
                                    <Input
                                        id="waba_id"
                                        name="waba_id"
                                        inputMode="numeric"
                                        required
                                    />
                                    <FieldError
                                        errors={[{ message: errors.waba_id }]}
                                    />
                                </Field>
                                <Field>
                                    <FieldLabel htmlFor="phone_number_id">
                                        {t('Phone number ID')}
                                    </FieldLabel>
                                    <Input
                                        id="phone_number_id"
                                        name="phone_number_id"
                                        inputMode="numeric"
                                        required
                                    />
                                    <FieldError
                                        errors={[
                                            { message: errors.phone_number_id },
                                        ]}
                                    />
                                </Field>
                                <Field className="sm:col-span-2">
                                    <FieldLabel htmlFor="access_token">
                                        {t('Permanent access token')}
                                    </FieldLabel>
                                    <Input
                                        id="access_token"
                                        name="access_token"
                                        type="password"
                                        autoComplete="off"
                                        required
                                    />
                                    <FieldDescription>
                                        {t(
                                            'A System User token with whatsapp_business_messaging and whatsapp_business_management. Stored encrypted, never shown again.',
                                        )}
                                    </FieldDescription>
                                    <FieldError
                                        errors={[
                                            { message: errors.access_token },
                                        ]}
                                    />
                                </Field>
                                <div className="sm:col-span-2">
                                    <Button type="submit" disabled={linking}>
                                        {linking && (
                                            <Spinner className="size-4" />
                                        )}
                                        {t('Link number')}
                                    </Button>
                                </div>
                            </form>
                        </CollapsibleContent>
                    </Collapsible>
                </CardContent>
            </Card>
        );
    }

    const tone =
        qualityTone[account.quality_rating ?? ''] ?? 'bg-muted-foreground/40';
    const tokenInvalid = account.status === 'token_invalid';
    const activeAutomations = automations.filter((a) => a.is_active);

    return (
        <Card>
            <CardHeader>
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="space-y-1">
                        <CardTitle className="flex items-center gap-2">
                            <ShieldCheck className="size-5 text-muted-foreground" />
                            {account.verified_name ?? t('Linked number')}
                            {account.is_default && (
                                <Badge
                                    variant="secondary"
                                    className="font-medium"
                                >
                                    <Star className="size-3" />
                                    {t('Default')}
                                </Badge>
                            )}
                        </CardTitle>
                        <CardDescription className="text-base font-medium text-foreground tabular-nums">
                            {account.display_phone_number}
                        </CardDescription>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <ReplaceTokenDialog account={account} />
                        {!account.is_default && (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    router.post(
                                        makeDefaultAccount(account.id).url,
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                <Star className="size-4" />
                                {t('Make default')}
                            </Button>
                        )}
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                router.post(
                                    refreshAccount(account.id).url,
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        >
                            <RefreshCw className="size-4" />
                            {t('Refresh')}
                        </Button>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="text-destructive hover:text-destructive"
                            onClick={() => setConfirmUnlink(true)}
                        >
                            <Unlink className="size-4" />
                            {t('Unlink')}
                        </Button>
                    </div>
                </div>
            </CardHeader>
            <CardContent>
                <dl className="grid gap-x-8 gap-y-4 text-sm sm:grid-cols-3">
                    <div>
                        <dt className="text-muted-foreground">{t('Status')}</dt>
                        <dd className="mt-1">
                            {tokenInvalid ? (
                                <Badge variant="destructive">
                                    {t('Token expired, replace it')}
                                </Badge>
                            ) : (
                                <Badge
                                    variant="outline"
                                    className="border-transparent bg-emerald-500/12 font-semibold text-emerald-700 dark:text-emerald-400"
                                >
                                    {t('Active')}
                                </Badge>
                            )}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">
                            {t('Quality rating')}
                        </dt>
                        <dd className="mt-1 flex items-center gap-2 font-medium">
                            <span
                                className={cn('size-2 rounded-full', tone)}
                                aria-hidden
                            />
                            {account.quality_rating
                                ? t(
                                      account.quality_rating.charAt(0) +
                                          account.quality_rating
                                              .slice(1)
                                              .toLowerCase(),
                                  )
                                : t('Not rated yet')}
                        </dd>
                    </div>
                    <div>
                        <dt className="text-muted-foreground">
                            {t('Daily limit')}
                        </dt>
                        <dd className="mt-1 font-medium">
                            {tierLabel(
                                account.messaging_tier,
                                account.daily_limit,
                                t,
                            )}
                        </dd>
                    </div>
                </dl>
                {stores.length > 0 && (
                    <div className="mt-6 border-t pt-5">
                        <Field>
                            <FieldLabel htmlFor={`stores-${account.id}`}>
                                {t('Stores sending from this number')}
                            </FieldLabel>
                            <div className="flex flex-wrap items-start gap-2">
                                <div className="min-w-64 flex-1">
                                    <MultiCombobox
                                        options={stores.map((s) => ({
                                            value: String(s.id),
                                            label: s.name,
                                        }))}
                                        value={assigned}
                                        onChange={setAssigned}
                                        placeholder={
                                            account.is_default
                                                ? t(
                                                      'Every store without its own number',
                                                  )
                                                : t('No store yet')
                                        }
                                    />
                                </div>
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={
                                        savingStores ||
                                        [...assigned].sort().join() ===
                                            [...storeIds.map(String)]
                                                .sort()
                                                .join()
                                    }
                                    onClick={() => {
                                        setSavingStores(true);
                                        router.put(
                                            assignStores(account.id).url,
                                            { store_ids: assigned.map(Number) },
                                            {
                                                preserveScroll: true,
                                                onFinish: () =>
                                                    setSavingStores(false),
                                            },
                                        );
                                    }}
                                >
                                    {savingStores && (
                                        <Spinner className="size-4" />
                                    )}
                                    {t('Save')}
                                </Button>
                            </div>
                            <FieldDescription>
                                {account.is_default
                                    ? t(
                                          'The default number also covers every store not assigned elsewhere.',
                                      )
                                    : t(
                                          'A store assigned here is moved away from its previous number.',
                                      )}
                            </FieldDescription>
                        </Field>
                    </div>
                )}
                <p className="mt-4 text-xs text-muted-foreground">
                    {account.last_synced_at &&
                        t('Checked with Meta :time', {
                            time: formatDateTime(account.last_synced_at),
                        })}
                    {' · '}
                    {t('Webhook')}:{' '}
                    <code className="rounded bg-muted px-1 py-0.5 text-[11px]">
                        {signup.webhook_url}
                    </code>
                </p>
            </CardContent>

            <AlertDialog open={confirmUnlink} onOpenChange={setConfirmUnlink}>
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>
                            {t('Unlink :number?', {
                                number: account.display_phone_number ?? '',
                            })}
                        </AlertDialogTitle>
                        <AlertDialogDescription asChild>
                            <div className="space-y-3">
                                <p>
                                    {t(
                                        'Auto-confirmation stops, templates are removed here (they stay in your Meta account), and these automations are disabled:',
                                    )}
                                </p>
                                {activeAutomations.length > 0 ? (
                                    <ul className="list-inside list-disc text-foreground">
                                        {activeAutomations.map((a) => (
                                            <li key={a.id}>{a.name}</li>
                                        ))}
                                    </ul>
                                ) : (
                                    <p className="text-muted-foreground">
                                        {t('No active automation.')}
                                    </p>
                                )}
                            </div>
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel>{t('Keep')}</AlertDialogCancel>
                        <AlertDialogAction
                            className="bg-destructive text-white hover:bg-destructive/90"
                            onClick={() =>
                                router.delete(destroyAccount(account.id).url, {
                                    preserveScroll: true,
                                })
                            }
                        >
                            {t('Unlink number')}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
        </Card>
    );
}
