import { router } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useTranslation } from '@/hooks/use-translation';
import { token as replaceToken } from '@/routes/whatsapp/accounts';
import type { WhatsAppAccount } from '@/types';

/** A new token for a linked number, checked with Meta before it is kept. */
export function ReplaceTokenDialog({ account }: { account: WhatsAppAccount }) {
    const { t } = useTranslation();
    const [open, setOpen] = useState(false);
    const [value, setValue] = useState('');
    const [error, setError] = useState<string>();
    const [processing, setProcessing] = useState(false);

    const change = (next: boolean) => {
        setOpen(next);
        // The token never lingers in a closed dialog.
        setValue('');
        setError(undefined);
    };

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        setProcessing(true);
        setError(undefined);
        router.post(
            replaceToken(account.id).url,
            { access_token: value.trim() },
            {
                preserveScroll: true,
                onSuccess: () => change(false),
                onError: (errors) => setError(errors.access_token),
                onFinish: () => setProcessing(false),
            },
        );
    };

    return (
        <Dialog open={open} onOpenChange={change}>
            <DialogTrigger asChild>
                <Button
                    type="button"
                    variant={
                        account.status === 'token_invalid'
                            ? 'default'
                            : 'outline'
                    }
                    size="sm"
                >
                    <KeyRound className="size-4" />
                    {t('Replace token')}
                </Button>
            </DialogTrigger>
            <DialogContent>
                <form onSubmit={submit} className="space-y-5">
                    <DialogHeader>
                        <DialogTitle>{t('Replace the token')}</DialogTitle>
                        <DialogDescription>
                            {t(
                                'Templates, automations, campaigns and stores stay as they are.',
                            )}
                        </DialogDescription>
                    </DialogHeader>
                    <Field data-invalid={Boolean(error) || undefined}>
                        <FieldLabel htmlFor="new_token">
                            {t('Permanent access token')}
                        </FieldLabel>
                        <Input
                            id="new_token"
                            type="password"
                            autoComplete="off"
                            required
                            value={value}
                            onChange={(e) => setValue(e.target.value)}
                            aria-invalid={Boolean(error) || undefined}
                        />
                        <FieldDescription>
                            {t(
                                'A System User token with whatsapp_business_messaging and whatsapp_business_management. Stored encrypted, never shown again.',
                            )}
                        </FieldDescription>
                        <FieldError errors={[{ message: error }]} />
                    </Field>
                    <DialogFooter>
                        <Button
                            type="submit"
                            disabled={processing || !value.trim()}
                        >
                            {processing && <Spinner className="size-4" />}
                            {t('Replace token')}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
