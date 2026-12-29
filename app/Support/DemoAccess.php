<?php

namespace App\Support;

/**
 * The credential demo stores, couriers and WhatsApp numbers carry
 * (see FakerSeeder). Whatever holds it is simulated: parcels, messages and
 * syncs succeed without any request leaving the server.
 *
 * It is derived from the application key, so nobody can type one in to
 * get a simulated account.
 */
class DemoAccess
{
    public static function credential(): string
    {
        return 'demo-'.hash_hmac('sha256', 'easyflow-demo-access', (string) config('app.key'));
    }

    public static function matches(?string $credential): bool
    {
        return $credential !== null && hash_equals(self::credential(), $credential);
    }
}
