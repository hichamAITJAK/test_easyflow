import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { toast } from 'sonner';
import { OrderViewDialog } from '@/components/orders/order-view-dialog';
import { Button } from '@/components/ui/button';
import { useTranslation } from '@/hooks/use-translation';
import { show } from '@/routes/orders';
import type { Order, PageProps } from '@/types';

/** An order named inside a text: opens it over the current page. */
export function OrderLink({
    orderId,
    children,
}: {
    orderId: number;
    children: ReactNode;
}) {
    const { t } = useTranslation();
    const { auth } = usePage<PageProps>().props;
    const [order, setOrder] = useState<Order | null>(null);
    const [loading, setLoading] = useState(false);

    const open = () => {
        setLoading(true);
        fetch(show.url(orderId), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        })
            .then((response) => (response.ok ? response.json() : null))
            .then((data: { order: Order } | null) => {
                if (data) {
                    setOrder(data.order);
                } else {
                    toast.error(t('This order cannot be opened.'));
                }
            })
            .catch(() => toast.error(t('This order cannot be opened.')))
            .finally(() => setLoading(false));
    };

    return (
        <>
            <Button
                type="button"
                variant="link"
                className="h-auto p-0 text-foreground underline"
                disabled={loading}
                onClick={open}
            >
                {children}
            </Button>
            <OrderViewDialog
                open={order !== null}
                onOpenChange={(isOpen) => !isOpen && setOrder(null)}
                order={order}
                isAdmin={
                    auth.user?.role === 'admin' ||
                    auth.user?.role === 'account_manager'
                }
            />
        </>
    );
}
