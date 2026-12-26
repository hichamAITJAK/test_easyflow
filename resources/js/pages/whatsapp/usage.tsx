import { Head } from '@inertiajs/react';
import { UsageCard } from '@/components/whatsapp/usage-card';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import type {
    WhatsAppAccount,
    WhatsAppAccountSummary,
    WhatsAppUsage,
} from '@/types';

export default function WhatsAppUsagePage({
    account,
    accounts,
    usage,
}: {
    account: WhatsAppAccount | null;
    accounts: WhatsAppAccountSummary[];
    usage: WhatsAppUsage;
}) {
    const { t } = useTranslation();

    return (
        <WhatsAppLayout account={account} accounts={accounts}>
            <Head title={t('WhatsApp usage')} />
            <h1 className="sr-only">{t('WhatsApp usage')}</h1>

            <UsageCard usage={usage} />
        </WhatsAppLayout>
    );
}
