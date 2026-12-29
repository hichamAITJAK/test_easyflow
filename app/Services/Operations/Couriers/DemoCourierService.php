<?php

namespace App\Services\Operations\Couriers;

use App\DTOs\Coliix\ColiixParcelDTO;
use App\Enums\OrderDeliveryStatus;
use App\Interfaces\DeliveryCourierInterface;
use App\Models\DeleveryCourrierCity;
use App\Models\Order;

/**
 * A demo courier account (see DemoAccess): a parcel is accepted at once
 * with an invented tracking number and price, and no courier is called.
 * Tracking never reports anything, so demo parcels keep their status.
 */
class DemoCourierService implements DeliveryCourierInterface
{
    public function addParcel(Order $order, ?DeleveryCourrierCity $city = null): ColiixParcelDTO
    {
        $fee = str_starts_with(mb_strtolower((string) $city?->name), 'casablanca') ? 20.0 : 35.0;

        return new ColiixParcelDTO(
            trackingNumber: self::trackingNumber(),
            message: null,
            deliveryCost: $fee,
            returnedCost: 0.0,
            refusedCost: 10.0,
        );
    }

    public static function trackingNumber(): string
    {
        do {
            $number = 'DM'.random_int(100000000, 999999999);
        } while (Order::withoutGlobalScopes()->where('courier_tracking_number', $number)->exists());

        return $number;
    }

    public function mapDeliveryStatus(string $status): ?OrderDeliveryStatus
    {
        return null;
    }

    public function getCurrentStatus(string $trackingNumber): ?string
    {
        return null;
    }

    public function syncCities(): void {}
}
