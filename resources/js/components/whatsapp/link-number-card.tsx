import { router } from '@inertiajs/react';
import { Link2 } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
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
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { formatUsd } from '@/lib/whatsapp-usage';
import { store as storeAccount } from '@/routes/whatsapp/accounts';

type SignupConfig = {
    app_id: string | null;
    config_id: string | null;
    api_version: string | null;
    /** What Meta charges for an order message, in USD. */
    utility_cost: number;
};

/** What the popup posts to the page that opened it. */
type SignupMessage = {
    type?: string;
    event?: string;
    data?: {
        waba_id?: string;
        phone_number_id?: string;
        error_message?: string;
    };
};

type SignupResult = {
    code?: string;
    waba_id?: string;
    phone_number_id?: string;
};

const FACEBOOK = /^https:\/\/([a-z0-9-]+\.)*facebook\.com$/;

/** How long the ids may arrive after the code. */
const IDS_WAIT_MS = 3000;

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

/**
 * Link a number (UC-W1). It runs Meta's Embedded Signup in a
 * popup: the SDK gives us a one-time code, the popup posts the WABA and
 * phone number ids, in either order, and the server does the exchange.
 * The configuration at Meta decides its version (4). Developers can
 * expand the manual form and paste a System User token instead.
 */
export function LinkNumberCard({
    signup,
    compact = false,
}: {
    signup: SignupConfig;
    /** The link form without the three explainer tiles, for "link another number". */
    compact?: boolean;
}) {
    const { t } = useTranslation();
    const [linking, setLinking] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [manualOpen, setManualOpen] = useState(false);
    const [sdkReady, setSdkReady] = useState(
        () => typeof window !== 'undefined' && Boolean(window.FB),
    );
    const resultRef = useRef<SignupResult>({});
    const waitRef = useRef<number>(undefined);

    const canEmbed = Boolean(signup.app_id && signup.config_id);

    // Load the Facebook SDK once, only when a link can happen.
    useEffect(() => {
        if (!canEmbed || typeof window === 'undefined' || window.FB) {
            return;
        }

        window.fbAsyncInit = () => {
            window.FB?.init({
                appId: signup.app_id,
                autoLogAppEvents: true,
                xfbml: false,
                version: signup.api_version ?? 'v27.0',
            });
            setSdkReady(true);
        };

        const script = document.createElement('script');
        script.src = 'https://connect.facebook.net/en_US/sdk.js';
        script.async = true;
        script.defer = true;
        script.crossOrigin = 'anonymous';
        document.body.appendChild(script);
    }, [canEmbed, signup.app_id, signup.api_version]);

    const submitLink = useCallback((payload: Record<string, string>) => {
        setLinking(true);
        setErrors({});
        router.post(storeAccount().url, payload, {
            preserveScroll: true,
            onError: (e) => setErrors(e as Record<string, string>),
            onFinish: () => setLinking(false),
        });
    }, []);

    // The code comes from the SDK and the ids from the popup: link once both
    // are here.
    const linkWhenReady = useCallback(() => {
        const { code, waba_id, phone_number_id } = resultRef.current;

        if (!code || !waba_id || !phone_number_id) {
            return;
        }

        window.clearTimeout(waitRef.current);
        resultRef.current = {};
        submitLink({ code, waba_id, phone_number_id });
    }, [submitLink]);

    useEffect(() => {
        const onMessage = (event: MessageEvent) => {
            if (!FACEBOOK.test(event.origin)) {
                return;
            }

            let message: SignupMessage | null;

            try {
                message =
                    typeof event.data === 'string'
                        ? JSON.parse(event.data)
                        : event.data;
            } catch {
                // Not ours.
                return;
            }

            if (message?.type !== 'WA_EMBEDDED_SIGNUP') {
                return;
            }

            const { waba_id, phone_number_id, error_message } =
                message.data ?? {};

            if (message.event === 'ERROR') {
                setErrors({
                    link: t('Meta stopped the signup: :detail', {
                        detail: error_message ?? t('unknown error'),
                    }),
                });
            } else if (waba_id && phone_number_id) {
                Object.assign(resultRef.current, { waba_id, phone_number_id });
                linkWhenReady();
            }
        };

        window.addEventListener('message', onMessage);

        return () => {
            window.removeEventListener('message', onMessage);
            window.clearTimeout(waitRef.current);
        };
    }, [linkWhenReady, t]);

    const startEmbeddedSignup = () => {
        if (!window.FB) {
            return;
        }

        window.clearTimeout(waitRef.current);
        resultRef.current = {};
        setErrors({});

        // Keeps Meta's own error when there is one.
        const closedEarly = () =>
            setErrors((current) =>
                current.link
                    ? current
                    : {
                          link: t(
                              'The Meta window closed before the number was shared. Try again.',
                          ),
                      },
            );

        window.FB.login(
            (response) => {
                const code = response.authResponse?.code;

                if (!code) {
                    closedEarly();

                    return;
                }

                resultRef.current.code = code;
                waitRef.current = window.setTimeout(closedEarly, IDS_WAIT_MS);
                linkWhenReady();
            },
            {
                config_id: signup.config_id,
                response_type: 'code',
                override_default_response_type: true,
                extras: { setup: {} },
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
                        'Connect the Meta Business account that owns your number. Meta bills you directly for messages; EasyFlow adds nothing.',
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
                                ':price for each order message delivered in Morocco, charged by Meta.',
                                { price: formatUsd(signup.utility_cost) },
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
                                : t('Link manually with a token (developers)')}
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
                                    errors={[{ message: errors.access_token }]}
                                />
                            </Field>
                            <div className="sm:col-span-2">
                                <Button type="submit" disabled={linking}>
                                    {linking && <Spinner className="size-4" />}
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
