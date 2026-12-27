<?php

namespace App\Enums;

use App\Models\Order;

/**
 * The triggers of the catalog (PRD 13.6). First, returning and
 * blacklisted customers are conditions on any of these.
 */
enum WhatsAppAutomationTrigger: string
{
    case ORDER_CREATED = 'order_created';
    case ORDER_CONFIRMED = 'order_confirmed';
    case ORDER_CANCELLED = 'order_cancelled';
    case ORDER_FAKE = 'order_fake';
    case NO_ANSWER = 'no_answer';
    case SHIPMENT_CREATED = 'shipment_created';
    case OUT_FOR_DELIVERY = 'out_for_delivery';
    case DELIVERY_FAILED = 'delivery_failed';
    case DELIVERED = 'delivered';
    case RETURNED = 'returned';
    case MESSAGE_RECEIVED = 'message_received';

    public function label(): string
    {
        return match ($this) {
            self::ORDER_CREATED => 'Order created',
            self::ORDER_CONFIRMED => 'Order confirmed',
            self::ORDER_CANCELLED => 'Order cancelled',
            self::ORDER_FAKE => 'Order marked as fake',
            self::NO_ANSWER => 'Customer did not answer a call',
            self::SHIPMENT_CREATED => 'Shipment created',
            self::OUT_FOR_DELIVERY => 'Out for delivery',
            self::DELIVERY_FAILED => 'Courier could not deliver',
            self::DELIVERED => 'Delivered',
            self::RETURNED => 'Returned or refused',
            self::MESSAGE_RECEIVED => 'Message received',
        };
    }

    /** @return 'order'|'shipping'|'message' */
    public function category(): string
    {
        return match ($this) {
            self::SHIPMENT_CREATED, self::OUT_FOR_DELIVERY, self::DELIVERY_FAILED, self::DELIVERED, self::RETURNED => 'shipping',
            self::MESSAGE_RECEIVED => 'message',
            default => 'order',
        };
    }

    /**
     * Whether what set the flow off is still true of the order. Checked
     * after every wait: a reminder to confirm must not reach a customer
     * whose order was confirmed in the meantime (PRD 13.6, stale steps).
     */
    public function stillHolds(Order $order): bool
    {
        $confirmation = $order->confirmation_status;
        $delivery = $order->delivery_status;

        return match ($this) {
            self::ORDER_CREATED, self::NO_ANSWER => in_array($confirmation, OrderConfirmationStatus::awaitingOutcome(), true),
            self::ORDER_CONFIRMED => in_array($confirmation, OrderConfirmationStatus::confirmedByCustomer(), true),
            self::ORDER_CANCELLED => $confirmation === OrderConfirmationStatus::CANCELLED,
            self::ORDER_FAKE => $confirmation === OrderConfirmationStatus::FAKE,
            self::SHIPMENT_CREATED => $confirmation === OrderConfirmationStatus::SUBMITTED_TO_COURIER
                && ! in_array($delivery, [
                    OrderDeliveryStatus::DELIVERED,
                    OrderDeliveryStatus::REFUSED,
                    OrderDeliveryStatus::RETURNED_IN_TRANSIT,
                    OrderDeliveryStatus::RETURN_RECEIVED,
                    OrderDeliveryStatus::CANCELLED_AT_COURIER,
                ], true),
            self::OUT_FOR_DELIVERY => $delivery === OrderDeliveryStatus::OUT_FOR_DELIVERY,
            self::DELIVERY_FAILED => $delivery === OrderDeliveryStatus::DELIVERY_ATTEMPT_FAILED,
            self::DELIVERED => $delivery === OrderDeliveryStatus::DELIVERED,
            self::RETURNED => in_array($delivery, [
                OrderDeliveryStatus::REFUSED,
                OrderDeliveryStatus::RETURNED_IN_TRANSIT,
                OrderDeliveryStatus::RETURN_RECEIVED,
            ], true),
            // Never waits. A run found waiting here started from an order,
            // before the flow was changed to answer messages.
            self::MESSAGE_RECEIVED => false,
        };
    }
}
