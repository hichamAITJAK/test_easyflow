import { Head } from '@inertiajs/react';
import { UsageCard } from '@/components/whatsapp/usage-card';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import type { WhatsAppAccount, WhatsAppUsage } from '@/types';

export default function WhatsAppUsagePage({
    account,
    usage,
}: {
    account: WhatsAppAccount | null;
    usage: WhatsAppUsage;
}) {
    const { t } = useTranslation();

    return (
        <WhatsAppLayout account={account}>
            <Head title={t('WhatsApp usage')} />
            <h1 className="sr-only">{t('WhatsApp usage')}</h1>

            <UsageCard usage={usage} />
        </WhatsAppLayout>
    );
}
