<?php

namespace App\Listeners\WhatsApp;

use App\Enums\OrderConfirmationStatus;
use App\Enums\OrderDeliveryStatus;
use App\Enums\WhatsAppAutomationTrigger;
use App\Events\Order\ConfirmationStatusChanged;
use App\Events\Order\DeliveryStatusChanged;
use App\Events\Order\OrderCreated;
use App\Services\Operations\WhatsApp\WhatsAppAutomationRunner;

/**
 * Maps order events onto the WhatsApp trigger catalog and hands them to
 * the runner, which only queues jobs — so this stays synchronous and
 * cheap, like the other order listeners.
 */
class RunWhatsAppAutomations
{
    public function __construct(private readonly WhatsAppAutomationRunner $runner) {}

    public function handleOrderCreated(OrderCreated $event): void
    {
        $this->runner->run($event->order, WhatsAppAutomationTrigger::ORDER_CREATED);
    }

    public function handleConfirmationStatusChanged(ConfirmationStatusChanged $event): void
    {
        $trigger = match ($event->toStatus) {
            OrderConfirmationStatus::CONFIRMED, OrderConfirmationStatus::CONFIRMED_FOLLOWUP => WhatsAppAutomationTrigger::ORDER_CONFIRMED,
            OrderConfirmationStatus::CANCELLED => WhatsAppAutomationTrigger::ORDER_CANCELLED,
            OrderConfirmationStatus::FAKE => WhatsAppAutomationTrigger::ORDER_FAKE,
            OrderConfirmationStatus::NO_ANSWER, OrderConfirmationStatus::BUSY, OrderConfirmationStatus::VOICEMAIL => WhatsAppAutomationTrigger::NO_ANSWER,
            OrderConfirmationStatus::SUBMITTED_TO_COURIER => WhatsAppAutomationTrigger::SHIPMENT_CREATED,
            default => null,
        };

        if ($trigger !== null) {
            $this->runner->run($event->order, $trigger);
        }
    }

    public function handleDeliveryStatusChanged(DeliveryStatusChanged $event): void
    {
        $trigger = match ($event->toStatus) {
            OrderDeliveryStatus::OUT_FOR_DELIVERY => WhatsAppAutomationTrigger::OUT_FOR_DELIVERY,
            OrderDeliveryStatus::DELIVERY_ATTEMPT_FAILED => WhatsAppAutomationTrigger::DELIVERY_FAILED,
            OrderDeliveryStatus::DELIVERED => WhatsAppAutomationTrigger::DELIVERED,
            OrderDeliveryStatus::REFUSED, OrderDeliveryStatus::RETURNED_IN_TRANSIT => WhatsAppAutomationTrigger::RETURNED,
            default => null,
        };

        if ($trigger !== null) {
            $this->runner->run($event->order, $trigger);
        }
    }
}
