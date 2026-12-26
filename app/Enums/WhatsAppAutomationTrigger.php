<?php

namespace App\Enums;

/**
 * Phase 1 trigger catalog (PRD 13.6, "Order" and "Shipping" rows that a
 * drawer-form automation can use). The full catalog arrives with the canvas.
 */
enum WhatsAppAutomationTrigger: string
{
    case ORDER_CREATED = 'order_created';
    case ORDER_CONFIRMED = 'order_confirmed';
    case ORDER_CANCELLED = 'order_cancelled';
    case OUT_FOR_DELIVERY = 'out_for_delivery';
    case DELIVERED = 'delivered';
    case RETURNED = 'returned';

    public function label(): string
    {
        return match ($this) {
            self::ORDER_CREATED => 'Order created',
            self::ORDER_CONFIRMED => 'Order confirmed',
            self::ORDER_CANCELLED => 'Order cancelled',
            self::OUT_FOR_DELIVERY => 'Out for delivery',
            self::DELIVERED => 'Delivered',
            self::RETURNED => 'Returned or refused',
        };
    }
}
