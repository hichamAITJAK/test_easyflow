import { Head } from '@inertiajs/react';
import { TemplatesGallery } from '@/components/whatsapp/templates-gallery';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import type {
    WhatsAppAccount,
    WhatsAppAccountSummary,
    WhatsAppTemplate,
} from '@/types';

export default function WhatsAppTemplates({
    account,
    accounts,
    templates,
    usedBy,
    variables,
    sample,
}: {
    account: WhatsAppAccount | null;
    accounts: WhatsAppAccountSummary[];
    templates: WhatsAppTemplate[];
    usedBy: Record<string, string[]>;
    variables: string[];
    sample: Record<string, string>;
}) {
    const { t } = useTranslation();

    return (
        <WhatsAppLayout account={account} accounts={accounts}>
            <Head title={t('WhatsApp templates')} />

            {account && (
                <TemplatesGallery
                    templates={templates}
                    variables={variables}
                    sample={sample}
                    usedBy={usedBy}
                    accountId={account.id}
                />
            )}
        </WhatsAppLayout>
    );
}
