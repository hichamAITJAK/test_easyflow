import { Head, Link } from '@inertiajs/react';
import { ArrowLeft } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { NumberCard } from '@/components/whatsapp/number-card';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import { index as numbersIndex } from '@/routes/whatsapp';
import type { WhatsAppAccount, WhatsAppAccountSummary } from '@/types';

/** Link a number (UC-W1): Embedded Signup, or a pasted token for developers. */
export default function WhatsAppLink({
    account,
    accounts,
    signup,
}: {
    account: WhatsAppAccount | null;
    accounts: WhatsAppAccountSummary[];
    signup: {
        app_id: string | null;
        config_id: string | null;
        api_version: string | null;
        webhook_url: string;
    };
}) {
    const { t } = useTranslation();

    return (
        <WhatsAppLayout
            account={account}
            accounts={accounts}
            actions={
                accounts.length > 0 && (
                    <Button asChild variant="ghost">
                        <Link href={numbersIndex()}>
                            <ArrowLeft className="size-4" />
                            {t('Back to numbers')}
                        </Link>
                    </Button>
                )
            }
        >
            <Head title={t('Link a WhatsApp number')} />
            <h1 className="sr-only">{t('Link a WhatsApp number')}</h1>

            <NumberCard
                account={null}
                automations={[]}
                signup={signup}
                compact={accounts.length > 0}
            />
        </WhatsAppLayout>
    );
}
