import { Head } from '@inertiajs/react';
import { AutomationsCard } from '@/components/whatsapp/automations-card';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import type {
    WhatsAppAccount,
    WhatsAppAccountSummary,
    WhatsAppAutomation,
    WhatsAppAutomationTrigger,
    WhatsAppTemplate,
} from '@/types';

export default function WhatsAppAutomations({
    account,
    accounts,
    templates,
    automations,
    stores,
    triggers,
}: {
    account: WhatsAppAccount | null;
    accounts: WhatsAppAccountSummary[];
    templates: WhatsAppTemplate[];
    automations: WhatsAppAutomation[];
    stores: { id: number; name: string }[];
    triggers: { value: WhatsAppAutomationTrigger; label: string }[];
}) {
    const { t } = useTranslation();

    return (
        <WhatsAppLayout account={account} accounts={accounts}>
            <Head title={t('WhatsApp automations')} />
            <h1 className="sr-only">{t('WhatsApp automations')}</h1>

            {account && (
                <AutomationsCard
                    automations={automations}
                    templates={templates}
                    stores={stores}
                    triggers={triggers}
                    accountId={account.id}
                />
            )}
        </WhatsAppLayout>
    );
}
