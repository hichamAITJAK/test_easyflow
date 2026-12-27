<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\OrderConfirmationStatus;
use App\Models\Order;
use App\Models\Scopes\BusinessScope;
use App\Models\Store;
use App\Models\WhatsAppAccount;

/**
 * What the buttons of the ready-made messages do, beyond Confirm, Edit
 * and Cancel (WhatsAppInboundHandler::act). Each one answers the customer
 * at once and, when a person has to act, raises a request.
 */
class WhatsAppButtonActions
{
    /** Every payload a button may carry, in templates and in replies. */
    public const PAYLOADS = [
        'confirm', 'edit', 'cancel', 'call_later',
        'available', 'postpone', 'tomorrow', 'other_day', 'delivery_cancel',
        'refusal_product', 'refusal_price', 'refusal_delay',
        'problem', 'rate_good', 'rate_bad',
        'products', 'track', 'agent',
    ];

    /** payload → tag kept on the order. The words are translated on screen. */
    private const TAGS = [
        'postpone' => 'Postponed by customer',
        'other_day' => 'Postponed by customer',
        'delivery_cancel' => 'No longer wants it',
        'refusal_product' => 'Refused: product',
        'refusal_price' => 'Refused: price',
        'refusal_delay' => 'Refused: delay',
        'problem' => 'Complaint',
        'rate_good' => 'Happy customer',
        'rate_bad' => 'Unhappy customer',
    ];

    /** Payloads a person has to follow up on. */
    private const ALERTS = ['call_later', 'postpone', 'tomorrow', 'other_day', 'delivery_cancel', 'problem', 'rate_bad', 'agent'];

    /** @var array<string, array<string, string>> */
    private const TEXTS = [
        'fr' => [
            'call_later' => "D'accord, un conseiller vous rappellera un peu plus tard. Vous pouvez nous écrire ici l'heure qui vous arrange.",
            'available' => 'Parfait, merci ! Le livreur vous appellera en arrivant.',
            'postpone' => "C'est noté. Quel jour vous arrange ? Écrivez-le ici, un conseiller prévient le livreur.",
            'tomorrow' => "C'est noté, nous demandons au livreur de repasser demain. Gardez votre téléphone allumé.",
            'other_day' => 'Quel jour vous arrange ? Écrivez-le ici, un conseiller prévient le livreur.',
            'delivery_cancel' => "C'est noté. Un conseiller vous contacte avant de renvoyer le colis.",
            'refusal' => 'Merci pour votre réponse, elle nous aide à nous améliorer.',
            'problem' => 'Nous sommes désolés. Décrivez-nous le problème ici, avec une photo si possible : un conseiller vous répond rapidement.',
            'rate_good' => 'Merci beaucoup ! Si vous avez une minute, écrivez-nous ici quelques mots sur votre commande.',
            'rate_bad' => "Nous sommes désolés. Dites-nous ce qui n'a pas été : un conseiller vous contacte.",
            'products' => 'Voici notre boutique : :url',
            'products_none' => 'Quel produit vous intéresse ? Écrivez-le ici, un conseiller vous répond.',
            'track' => 'Votre commande {{order_reference}} : {{delivery_status}}. {{tracking}}',
            'track_none' => 'Nous ne trouvons pas de commande avec ce numéro. Avec quel numéro avez-vous commandé ?',
            'agent' => 'Bien sûr. Un conseiller va vous répondre ici ou vous appeler.',
        ],
        'ar' => [
            'call_later' => 'حسناً، سيتصل بك أحد مستشارينا لاحقاً. يمكنك أن تكتب لنا هنا الوقت المناسب لك.',
            'available' => 'ممتاز، شكراً! سيتصل بك الموزع عند وصوله.',
            'postpone' => 'تم التسجيل. ما اليوم المناسب لك؟ اكتبه هنا وسيخبر مستشارنا الموزع.',
            'tomorrow' => 'تم التسجيل، سنطلب من الموزع العودة غداً. أبقِ هاتفك مفتوحاً.',
            'other_day' => 'ما اليوم المناسب لك؟ اكتبه هنا وسيخبر مستشارنا الموزع.',
            'delivery_cancel' => 'تم التسجيل. سيتصل بك أحد مستشارينا قبل إرجاع الطرد.',
            'refusal' => 'شكراً على جوابك، فهو يساعدنا على التحسن.',
            'problem' => 'نأسف لذلك. صف لنا المشكلة هنا مع صورة إن أمكن، وسيجيبك أحد مستشارينا بسرعة.',
            'rate_good' => 'شكراً جزيلاً! إن كان لديك دقيقة، اكتب لنا هنا كلمات قليلة عن طلبك.',
            'rate_bad' => 'نأسف لذلك. أخبرنا بما لم يعجبك وسيتصل بك أحد مستشارينا.',
            'products' => 'هذا متجرنا: :url',
            'products_none' => 'ما المنتج الذي يهمك؟ اكتبه هنا وسيجيبك أحد مستشارينا.',
            'track' => 'طلبك {{order_reference}}: {{delivery_status}}. {{tracking}}',
            'track_none' => 'لم نجد طلباً بهذا الرقم. بأي رقم قمت بالطلب؟',
            'agent' => 'بالتأكيد. سيجيبك أحد مستشارينا هنا أو يتصل بك.',
        ],
        'en' => [
            'call_later' => 'Sure, an agent will call you back a little later. You can write the time that suits you here.',
            'available' => 'Perfect, thank you! The driver will call you on arrival.',
            'postpone' => 'Noted. Which day suits you? Write it here and an agent will tell the driver.',
            'tomorrow' => 'Noted, we are asking the driver to come back tomorrow. Please keep your phone on.',
            'other_day' => 'Which day suits you? Write it here and an agent will tell the driver.',
            'delivery_cancel' => 'Noted. An agent will contact you before the parcel is sent back.',
            'refusal' => 'Thank you for your answer, it helps us improve.',
            'problem' => 'We are sorry. Describe the problem here, with a photo if you can: an agent will answer quickly.',
            'rate_good' => 'Thank you so much! If you have a minute, write us a few words about your order here.',
            'rate_bad' => 'We are sorry. Tell us what went wrong: an agent will contact you.',
            'products' => 'Here is our shop: :url',
            'products_none' => 'Which product interests you? Write it here and an agent will answer.',
            'track' => 'Your order {{order_reference}}: {{delivery_status}}. {{tracking}}',
            'track_none' => 'We cannot find an order with this number. Which number did you order with?',
            'agent' => 'Of course. An agent will answer you here or call you.',
        ],
    ];

    public function __construct(
        private readonly WhatsAppMessenger $messenger,
        private readonly WhatsAppAlertService $alerts,
        private readonly WhatsAppReplyText $replies,
    ) {}

    /**
     * @param  Order|null  $order  the one the tapped message was about
     */
    public function handle(WhatsAppAccount $account, ?Order $order, string $payload, string $phone, string $language): void
    {
        if (! in_array($payload, self::PAYLOADS, true) || in_array($payload, ['confirm', 'edit', 'cancel'], true)) {
            return;
        }

        $order ??= $this->latestOrder($account, $phone);

        if ($order !== null && isset(self::TAGS[$payload])) {
            $order->addWhatsAppTag(self::TAGS[$payload]);
        }

        if ($order !== null && in_array($payload, ['call_later', 'agent'], true)
            && in_array($order->confirmation_status, OrderConfirmationStatus::awaitingOutcome(), true)) {
            $order->forceFill(['whatsapp_agent_requested' => true])->save();
        }

        $url = $payload === 'products' ? self::shopUrl($account, $order) : null;

        if (in_array($payload, self::ALERTS, true) || ($payload === 'products' && $url === null)) {
            $this->alerts->raise($account, $order, $phone, $payload, pause: $payload === 'agent');
        }

        $key = match (true) {
            str_starts_with($payload, 'refusal_') => 'refusal',
            $payload === 'products' && $url === null => 'products_none',
            $payload === 'track' && $order === null => 'track_none',
            default => $payload,
        };

        $text = self::TEXTS[WhatsAppCancelReasons::language($language)][$key] ?? null;

        if ($text === null) {
            return;
        }

        $text = $payload === 'track'
            ? $this->replies->for($text, null, $order, $account) ?? $text
            : str_replace(':url', (string) $url, $text);

        $this->messenger->sendText($account, $order, $phone, $text);
    }

    /** The shop a customer of this number can open, when it has one online. */
    public static function shopUrl(WhatsAppAccount $account, ?Order $order): ?string
    {
        $domain = $order?->store_id
            ? Store::withoutGlobalScopes()->whereKey($order->store_id)->value('domain')
            : null;

        $domain = $domain
            ?: $account->stores()->withoutGlobalScopes()->whereNotNull('stores.domain')->value('stores.domain')
            ?: Store::withoutGlobalScopes()->where('business_id', $account->business_id)->whereNotNull('domain')->orderBy('id')->value('domain');

        $domain = trim((string) $domain);

        return $domain === '' ? null : (preg_match('#^https?://#i', $domain) === 1 ? $domain : 'https://'.$domain);
    }

    private function latestOrder(WhatsAppAccount $account, string $phone): ?Order
    {
        return Order::withoutGlobalScope(BusinessScope::class)
            ->where('business_id', $account->business_id)
            ->where('customer_phone_hash', WhatsAppOptoutService::hash($phone))
            ->where('is_test', false)
            ->latest('ordered_at')
            ->latest('id')
            ->first();
    }
}
