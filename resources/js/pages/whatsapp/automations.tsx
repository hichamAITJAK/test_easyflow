import { Head } from '@inertiajs/react';
import { AutomationsTable } from '@/components/whatsapp/automations-table';
import { QuietHoursCard } from '@/components/whatsapp/quiet-hours-card';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import type {
    WhatsAppAccount,
    WhatsAppAccountSummary,
    WhatsAppAutomation,
    WhatsAppTemplate,
    WhatsAppTriggerOption,
} from '@/types';

export default function WhatsAppAutomations({
    account,
    accounts,
    templates,
    automations,
    stores,
    agents,
    sources,
    triggers,
}: {
    account: WhatsAppAccount | null;
    accounts: WhatsAppAccountSummary[];
    templates: WhatsAppTemplate[];
    automations: WhatsAppAutomation[];
    stores: { id: number; name: string }[];
    agents: { id: number; name: string }[];
    sources: { value: string; label: string }[];
    triggers: WhatsAppTriggerOption[];
}) {
    const { t } = useTranslation();

    return (
        <WhatsAppLayout account={account} accounts={accounts}>
            <Head title={t('WhatsApp automations')} />
            <h1 className="sr-only">{t('WhatsApp automations')}</h1>

            {account && (
                <>
                    <AutomationsTable
                        automations={automations}
                        templates={templates}
                        stores={stores}
                        agents={agents}
                        sources={sources}
                        triggers={triggers}
                        account={account}
                    />
                    <QuietHoursCard key={account.id} account={account} />
                </>
            )}
        </WhatsAppLayout>
    );
}
