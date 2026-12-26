import { Head } from '@inertiajs/react';
import { TemplatesCard } from '@/components/whatsapp/templates-card';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import type { WhatsAppAccount, WhatsAppTemplate } from '@/types';

export default function WhatsAppTemplates({
    account,
    templates,
    usedTemplateIds,
    variables,
    sample,
}: {
    account: WhatsAppAccount | null;
    templates: WhatsAppTemplate[];
    usedTemplateIds: number[];
    variables: string[];
    sample: Record<string, string>;
}) {
    const { t } = useTranslation();

    return (
        <WhatsAppLayout account={account}>
            <Head title={t('WhatsApp templates')} />
            <h1 className="sr-only">{t('WhatsApp templates')}</h1>

            <TemplatesCard
                templates={templates}
                variables={variables}
                sample={sample}
                usedTemplateIds={usedTemplateIds}
            />
        </WhatsAppLayout>
    );
}
