import { Head } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { AutoConfirmationCard } from '@/components/whatsapp/auto-confirmation-card';
import { NumberCard } from '@/components/whatsapp/number-card';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import type { WhatsAppAccount, WhatsAppNumber } from '@/types';

/**
 * Numbers (UC-W1, Phase 2): every linked number with its stores and
 * its auto-confirmation settings, default first, and a way to link one
 * more. Setup begins here.
 */
export default function WhatsAppNumbers({
    account,
    accounts,
    stores,
    signup,
}: {
    account: WhatsAppAccount | null;
    accounts: WhatsAppNumber[];
    stores: { id: number; name: string }[];
    signup: {
        app_id: string | null;
        config_id: string | null;
        api_version: string | null;
        webhook_url: string;
    };
}) {
    const { t } = useTranslation();
    const [linkingAnother, setLinkingAnother] = useState(false);

    return (
        <WhatsAppLayout account={account} accounts={accounts}>
            <Head title={t('WhatsApp numbers')} />
            <h1 className="sr-only">{t('WhatsApp numbers')}</h1>

            {accounts.length === 0 && (
                <NumberCard account={null} automations={[]} signup={signup} />
            )}

            {accounts.map((number) => (
                <section key={number.id} className="space-y-4">
                    <NumberCard
                        account={number}
                        automations={number.automations}
                        signup={signup}
                        stores={stores}
                        storeIds={number.store_ids}
                    />
                    <AutoConfirmationCard
                        account={number}
                        templates={number.templates}
                    />
                </section>
            ))}

            {accounts.length > 0 &&
                (linkingAnother ? (
                    <NumberCard
                        account={null}
                        automations={[]}
                        signup={signup}
                        compact
                    />
                ) : (
                    <div className="flex justify-center">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setLinkingAnother(true)}
                        >
                            <Plus className="size-4" />
                            {t('Link another number')}
                        </Button>
                    </div>
                ))}
        </WhatsAppLayout>
    );
}
