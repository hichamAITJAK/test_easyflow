import { Head, Link } from '@inertiajs/react';
import { Phone, Plus } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Empty,
    EmptyContent,
    EmptyDescription,
    EmptyHeader,
    EmptyMedia,
    EmptyTitle,
} from '@/components/ui/empty';
import { NumberAlerts } from '@/components/whatsapp/number/number-alerts';
import { NumberDialogs } from '@/components/whatsapp/number/number-dialogs';
import type { NumberDialog } from '@/components/whatsapp/number/number-dialogs';
import { NumberRowCard } from '@/components/whatsapp/number/number-row-card';
import { StoreRoutingCard } from '@/components/whatsapp/number/store-routing-card';
import { useTranslation } from '@/hooks/use-translation';
import WhatsAppLayout from '@/layouts/whatsapp/layout';
import { link as linkNumber } from '@/routes/whatsapp';
import type { WhatsAppAccount, WhatsAppNumberRow } from '@/types';

/**
 * The linked numbers (UC-W1): what needs a look, how each number is
 * doing, and which one every store sends from.
 */
export default function WhatsAppNumbers({
    account,
    accounts,
    stores,
    sample,
}: {
    account: WhatsAppAccount | null;
    accounts: WhatsAppNumberRow[];
    stores: { id: number; name: string }[];
    sample: Record<string, string>;
}) {
    const { t } = useTranslation();
    const [dialog, setDialog] = useState<NumberDialog | null>(null);

    const link = (
        <Button asChild>
            <Link href={linkNumber()}>
                <Plus />
                {t('Link a number')}
            </Link>
        </Button>
    );

    return (
        <WhatsAppLayout
            account={account}
            accounts={accounts}
            actions={accounts.length > 0 && link}
        >
            <Head title={t('WhatsApp numbers')} />
            <h1 className="sr-only">{t('WhatsApp numbers')}</h1>

            {accounts.length === 0 ? (
                <Empty className="border py-16">
                    <EmptyHeader>
                        <EmptyMedia variant="icon">
                            <Phone />
                        </EmptyMedia>
                        <EmptyTitle>{t('No number linked yet')}</EmptyTitle>
                        <EmptyDescription>
                            {t(
                                'Link the WhatsApp Business number your customers know. Meta bills you directly for messages; EasyFlow adds nothing.',
                            )}
                        </EmptyDescription>
                    </EmptyHeader>
                    <EmptyContent>{link}</EmptyContent>
                </Empty>
            ) : (
                <>
                    <NumberAlerts
                        numbers={accounts}
                        onReplaceToken={(number) =>
                            setDialog({ kind: 'token', number })
                        }
                    />
                    <div className="space-y-4">
                        {accounts.map((number) => (
                            <NumberRowCard
                                key={number.id}
                                number={number}
                                onOpen={(kind) => setDialog({ kind, number })}
                            />
                        ))}
                    </div>
                    {stores.length > 0 && (
                        <StoreRoutingCard stores={stores} numbers={accounts} />
                    )}
                </>
            )}

            <NumberDialogs
                dialog={dialog}
                onClose={() => setDialog(null)}
                stores={stores}
                sample={sample}
            />
        </WhatsAppLayout>
    );
}
