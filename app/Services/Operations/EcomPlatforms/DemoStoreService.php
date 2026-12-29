<?php

namespace App\Services\Operations\EcomPlatforms;

use App\Interfaces\EcomPlatformInterface;
use App\Models\Store;
use Carbon\CarbonInterface;

/**
 * A demo store (see DemoAccess): connected and always up to date, with
 * nothing new to load and no platform behind it.
 */
class DemoStoreService implements EcomPlatformInterface
{
    public function __construct(private readonly Store $store) {}

    public function getStoreDetails(): array
    {
        return ['name' => $this->store->name, 'domain' => $this->store->domain];
    }

    public function loadProducts(): array
    {
        return [];
    }

    public function loadOrders(?CarbonInterface $since = null): array
    {
        return [];
    }

    public function registerOrderWebhook(): void {}

    public function deregisterOrderWebhook(): void {}
}
