<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\OrderCancelReason;
use App\Models\Order;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppMessage;

/**
 * "Why are you cancelling?" (PRD 13.5), asked by a Cancel tap and by
 * automations. Price and delay can still be saved by a call, so those
 * two go to an agent instead of cancelling.
 */
class WhatsAppCancelReasons
{
    /** Prefix of the list rows. */
    public const PREFIX = 'cancel_reason:';

    /** Not a cancel reason of ours: it never cancels. */
    public const DELAY = 'delay';

    /** An agent tries to save these before anything is cancelled. */
    public const SAVEABLE = [self::DELAY, 'price_too_high', 'found_cheaper'];

    private const PROMPT = [
        'fr' => ['Nous sommes désolés. Pouvez-vous nous dire pourquoi vous annulez ?', 'Choisir une raison'],
        'ar' => ['نأسف لذلك. هل يمكنك إخبارنا بسبب الإلغاء؟', 'اختر السبب'],
        'en' => ['Sorry to hear that. Could you tell us why you are cancelling?', 'Choose a reason'],
    ];

    private const TITLES = [
        'fr' => [
            'client_changed_mind' => "J'ai changé d'avis",
            'price_too_high' => 'Prix trop élevé',
            self::DELAY => 'Livraison trop longue',
            'found_cheaper' => 'Trouvé moins cher',
            'duplicate_order' => 'Commandé par erreur',
            'other' => 'Autre raison',
        ],
        'ar' => [
            'client_changed_mind' => 'غيرت رأيي',
            'price_too_high' => 'الثمن مرتفع',
            self::DELAY => 'التوصيل طويل',
            'found_cheaper' => 'وجدت أرخص',
            'duplicate_order' => 'طلبت بالخطأ',
            'other' => 'سبب آخر',
        ],
        'en' => [
            'client_changed_mind' => 'I changed my mind',
            'price_too_high' => 'Price too high',
            self::DELAY => 'Delivery takes too long',
            'found_cheaper' => 'Found it cheaper',
            'duplicate_order' => 'Ordered by mistake',
            'other' => 'Other reason',
        ],
    ];

    public function __construct(private readonly WhatsAppMessenger $messenger) {}

    public function ask(WhatsAppAccount $account, Order $order, string $phone, string $language, ?int $automationId = null): WhatsAppMessage
    {
        $lang = self::language($language);
        [$prompt, $button] = self::PROMPT[$lang];

        return $this->messenger->sendList($account, $order, $phone, $prompt, $button, array_map(
            fn (string $reason): array => ['id' => self::PREFIX.$reason, 'title' => self::TITLES[$lang][$reason]],
            array_keys(self::TITLES[$lang]),
        ), $automationId);
    }

    /** What a tapped row means; null when an agent should call first. */
    public static function reason(string $payload): ?OrderCancelReason
    {
        $value = substr($payload, strlen(self::PREFIX));

        return in_array($value, self::SAVEABLE, true)
            ? null
            : OrderCancelReason::tryFrom($value) ?? OrderCancelReason::CLIENT_CHANGED_MIND;
    }

    /** ar_MA is Arabic, en_US English, anything unknown French. */
    public static function language(string $language): string
    {
        return match (substr($language, 0, 2)) {
            'ar' => 'ar',
            'en' => 'en',
            default => 'fr',
        };
    }
}
