import { Head } from '@inertiajs/react';
import { AutoConfirmationCard } from '@/components/whatsapp/auto-confirmation-card';
import { NumberCard } from '@/components/whatsapp/number-card';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import type {
    WhatsAppAccount,
    WhatsAppAutomation,
    WhatsAppTemplate,
} from '@/types';

/**
 * Numbers (UC-W1) and the auto-confirmation switch that lives on the
 * number: the first page of the section, where setup begins.
 */
export default function WhatsAppNumbers({
    account,
    templates,
    automations,
    signup,
}: {
    account: WhatsAppAccount | null;
    templates: WhatsAppTemplate[];
    automations: WhatsAppAutomation[];
    signup: {
        app_id: string | null;
        config_id: string | null;
        api_version: string | null;
        webhook_url: string;
    };
}) {
    const { t } = useTranslation();

    return (
        <WhatsAppLayout account={account}>
            <Head title={t('WhatsApp numbers')} />
            <h1 className="sr-only">{t('WhatsApp numbers')}</h1>

            <NumberCard
                account={account}
                automations={automations}
                signup={signup}
            />
            {account && (
                <AutoConfirmationCard account={account} templates={templates} />
            )}
        </WhatsAppLayout>
    );
}
