import { Head } from '@inertiajs/react';
import { Megaphone } from 'lucide-react';
import {
    Empty,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import type { WhatsAppAccount, WhatsAppAccountSummary } from '@/types';

/** Campaigns arrive in Phase 3 (PRD 13.7); the tab tells the owner what is coming. */
export default function WhatsAppCampaigns({
    account,
    accounts,
}: {
    account: WhatsAppAccount | null;
    accounts: WhatsAppAccountSummary[];
}) {
    const { t } = useTranslation();

    return (
        <WhatsAppLayout account={account} accounts={accounts}>
            <Head title={t('WhatsApp campaigns')} />
            <h1 className="sr-only">{t('WhatsApp campaigns')}</h1>

            <Empty className="border py-16">
                <EmptyHeader>
                    <EmptyMedia variant="icon">
                        <Megaphone />
                    </EmptyMedia>
                    <EmptyTitle>{t('Campaigns are coming')}</EmptyTitle>
                    <EmptyDescription>
                        {t(
                            'Send an approved Marketing template to your own customers, filtered by city, store or last order, with delivery and reply stats per message. Until then, templates and automations cover the order flow.',
                        )}
                    </EmptyDescription>
                </EmptyHeader>
            </Empty>
        </WhatsAppLayout>
    );
}
