<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\OrderConfirmationStatus;
use App\Enums\OrderDeliveryStatus;
use App\Models\Order;
use App\Models\WhatsAppAccount;

/**
 * The free text a keyword automation answers with (PRD 13.6), its
 * variables filled in from the customer's latest order.
 */
class WhatsAppReplyText
{
    public const VARIABLES = ['customer_name', 'order_reference', 'delivery_status', 'product', 'total', 'store_name', 'tracking', 'shop_link', 'opening_time'];

    /** These mean nothing without an order. */
    private const NEEDS_ORDER = ['order_reference', 'delivery_status', 'product', 'total'];

    public function __construct(private readonly WhatsAppTemplateService $templates) {}

    /**
     * The reply for this customer, or null when it speaks of an order they
     * do not have and no other text was written for that case.
     */
    public function for(string $text, ?string $withoutOrder, ?Order $order, WhatsAppAccount $account): ?string
    {
        if ($order === null && array_intersect(self::variables($text), self::NEEDS_ORDER) !== []) {
            if (! filled($withoutOrder)) {
                return null;
            }

            $text = (string) $withoutOrder;
        }

        $values = $order !== null
            ? [
                ...$this->templates->valuesFor($order),
                'delivery_status' => $this->status($order, $this->isArabic($text) ? 'ar' : 'fr'),
                'tracking' => $this->tracking($order, $this->isArabic($text)),
            ]
            : ['store_name' => (string) $account->verified_name, 'tracking' => ''];

        $values['opening_time'] = $account->quiet_end ?? '09:00';
        $values['shop_link'] = str_contains($text, 'shop_link') ? (string) WhatsAppButtonActions::shopUrl($account, $order) : '';

        if ($order === null || trim((string) $order->customer_name) === '') {
            $values['customer_name'] = '';
        }

        // An empty name leaves "Bonjour , ..." behind.
        $reply = $this->templates->render($text, $values);
        $reply = (string) preg_replace(['/[ \t]{2,}/u', '/[ \t]+([,.،])/u'], [' ', '$1'], $reply);

        return trim($reply) !== '' ? trim($reply) : null;
    }

    /**
     * @return array<int, string>
     */
    public static function variables(string $text): array
    {
        preg_match_all('/\{\{\s*([^{}]*?)\s*\}\}/', $text, $matches);

        return array_values(array_unique($matches[1]));
    }

    /** A whole sentence, so that nothing dangles before the parcel ships. */
    private function tracking(Order $order, bool $arabic): string
    {
        $number = trim((string) $order->courier_tracking_number);

        return $number === '' ? '' : ($arabic ? "رقم التتبع: {$number}" : "Numéro de suivi : {$number}");
    }

    /** Where the order stands, in words meant for the customer. */
    private function status(Order $order, string $language): string
    {
        [$fr, $ar] = match ($order->delivery_status) {
            OrderDeliveryStatus::AWAITING_PICKUP, OrderDeliveryStatus::READY_FOR_PICKUP => ['en préparation', 'قيد التحضير'],
            OrderDeliveryStatus::IN_TRANSIT, OrderDeliveryStatus::CHANGED => ['en route', 'في الطريق'],
            OrderDeliveryStatus::OUT_FOR_DELIVERY => ['en cours de livraison', 'مع الموزع'],
            OrderDeliveryStatus::POSTPONED => ['livraison reportée', 'تم تأجيل التوصيل'],
            OrderDeliveryStatus::DELIVERY_ATTEMPT_FAILED => ["le livreur n'a pas pu vous joindre", 'لم يتمكن الموزع من الوصول إليك'],
            OrderDeliveryStatus::REFUSED => ['refusée', 'مرفوض'],
            OrderDeliveryStatus::DELIVERED => ['livrée', 'تم التوصيل'],
            OrderDeliveryStatus::RETURNED_IN_TRANSIT, OrderDeliveryStatus::RETURN_RECEIVED => ['retournée', 'تم الإرجاع'],
            OrderDeliveryStatus::CANCELLED_AT_COURIER => ['annulée', 'ملغى'],
            null => match ($order->confirmation_status) {
                OrderConfirmationStatus::CONFIRMED, OrderConfirmationStatus::CONFIRMED_FOLLOWUP, OrderConfirmationStatus::SUBMITTED_TO_COURIER => ['confirmée, en préparation', 'مؤكد وقيد التحضير'],
                OrderConfirmationStatus::CANCELLED, OrderConfirmationStatus::FAKE => ['annulée', 'ملغى'],
                default => ['en attente de confirmation', 'في انتظار التأكيد'],
            },
        };

        return $language === 'ar' ? $ar : $fr;
    }

    private function isArabic(string $text): bool
    {
        return preg_match('/\p{Arabic}/u', $text) === 1;
    }
}
