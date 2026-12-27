import { router } from '@inertiajs/react';
import { useState } from 'react';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslation } from '@/hooks/use-translation';
import { number as assignNumber } from '@/routes/whatsapp/stores';
import type { WhatsAppNumberRow } from '@/types';

const DEFAULT = 'default';

/** The same assignment seen from the stores: one number each. */
export function StoreRoutingCard({
    stores,
    numbers,
}: {
    stores: { id: number; name: string }[];
    numbers: WhatsAppNumberRow[];
}) {
    const { t } = useTranslation();
    const [saving, setSaving] = useState<number | null>(null);
    const fallback = numbers.find((n) => n.is_default);

    const assign = (storeId: number, value: string) =>
        router.put(
            assignNumber(storeId).url,
            {
                whatsapp_account_id: value === DEFAULT ? null : Number(value),
            },
            {
                preserveScroll: true,
                onStart: () => setSaving(storeId),
                onFinish: () => setSaving(null),
            },
        );

    return (
        <Card className="gap-0 pb-0">
            <CardHeader className="border-b">
                <CardTitle>{t('Which number sends for each store')}</CardTitle>
                <CardDescription>
                    {t(
                        'Customers of a store receive its messages from this number.',
                    )}
                </CardDescription>
            </CardHeader>
            <CardContent className="divide-y px-0">
                {stores.map((store) => {
                    const own = numbers.find((n) =>
                        n.stores.some((s) => s.id === store.id),
                    );
                    const sender = own ?? fallback;

                    return (
                        <div
                            key={store.id}
                            className="grid items-center gap-2 px-4 py-2.5 sm:grid-cols-[1fr_22rem]"
                        >
                            <div className="min-w-0">
                                <p className="truncate font-medium">
                                    {store.name}
                                </p>
                                {sender && sender.status !== 'active' && (
                                    <p className="text-xs text-destructive-text">
                                        {t('This number cannot send right now')}
                                    </p>
                                )}
                            </div>
                            <Select
                                value={own ? String(own.id) : DEFAULT}
                                onValueChange={(value) =>
                                    assign(store.id, value)
                                }
                                disabled={saving === store.id}
                            >
                                <SelectTrigger
                                    className="w-full"
                                    aria-label={t('Number for :store', {
                                        store: store.name,
                                    })}
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value={DEFAULT}>
                                        {t('Default number')}
                                        {fallback && (
                                            <span className="text-muted-foreground tabular-nums">
                                                {' '}
                                                ({fallback.display_phone_number}
                                                )
                                            </span>
                                        )}
                                    </SelectItem>
                                    {numbers.map((n) => (
                                        <SelectItem
                                            key={n.id}
                                            value={String(n.id)}
                                        >
                                            <span className="tabular-nums">
                                                {n.display_phone_number}
                                            </span>
                                            {n.verified_name && (
                                                <span className="text-muted-foreground">
                                                    {' '}
                                                    · {n.verified_name}
                                                </span>
                                            )}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    );
                })}
            </CardContent>
        </Card>
    );
}
