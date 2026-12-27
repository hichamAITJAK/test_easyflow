<?php

namespace App\Services\Operations\WhatsApp;

use App\Models\CustomerOptout;
use App\Support\PhoneNumber;
use Illuminate\Support\Str;

/**
 * Who no longer wants campaigns (PRD 13.7), and how a customer says so.
 */
class WhatsAppOptoutService
{
    /** Words that mean "stop" on their own. */
    private const STOP = ['stop', 'stopp', 'arret', 'arreter', 'arretez', 'unsubscribe', 'desabonner', 'desabonnement', 'desinscrire', 'desinscription', 'توقف', 'توقفوا', 'قف', 'ستوب', 'حبس', 'حبسو', 'حبسوا'];

    /** Words that may stand next to one without changing its meaning. */
    private const FILLER = ['svp', 'please', 'pls', 'merci', 'thanks', 'pub', 'pubs', 'publicite', 'publicites', 'promo', 'promos', 'promotion', 'promotions', 'offre', 'offres', 'message', 'messages', 'marketing', 'whatsapp', 'me', 'les', 'la', 'le', 'de', 'all', 'شكرا', 'عافاك', 'الرسائل', 'رسائل', 'الاعلانات', 'الإعلانات'];

    /** Whole sentences, once normalized. */
    private const PHRASES = ['ne plus recevoir', 'ne plus recevoir de messages', 'ne plus m envoyer de messages', 'opt out', 'الغاء الاشتراك', 'إلغاء الاشتراك', 'الغاء الإشتراك', 'لا ترسلوا', 'لا اريد رسائل', 'لا أريد رسائل'];

    /**
     * Whether the whole message is a request to stop. "Stop svp" is;
     * "stop, je veux changer la taille" is about an order and is not.
     */
    public function isStop(?string $text): bool
    {
        $normalized = self::normalize((string) $text);

        if ($normalized === '') {
            return false;
        }

        if (in_array($normalized, self::PHRASES, true)) {
            return true;
        }

        $words = explode(' ', $normalized);

        return array_intersect($words, self::STOP) !== []
            && array_diff($words, self::STOP, self::FILLER) === [];
    }

    /**
     * @return bool true when this phone had not opted out before
     */
    public function record(int $businessId, string $phone, string $source): bool
    {
        return CustomerOptout::withoutGlobalScopes()->firstOrCreate(
            ['business_id' => $businessId, 'phone_hash' => self::hash($phone)],
            ['phone' => PhoneNumber::format($phone) ?? $phone, 'source' => $source, 'opted_out_at' => now()],
        )->wasRecentlyCreated;
    }

    public function has(int $businessId, string $phoneHash): bool
    {
        return CustomerOptout::withoutGlobalScopes()
            ->where('business_id', $businessId)
            ->where('phone_hash', $phoneHash)
            ->exists();
    }

    /**
     * Customers and orders are hashed on the local spelling (06…); Meta
     * sends 2126…. Everything here goes through the same spelling.
     */
    public static function hash(string $phone): string
    {
        return hash('sha256', PhoneNumber::format($phone) ?? $phone);
    }

    /** Lower case, no Latin accents, words separated by one space. */
    public static function normalize(string $text): string
    {
        // Latin accents only: ascii() would transliterate Arabic.
        $text = (string) preg_replace_callback('/[\x{00C0}-\x{017F}]/u', fn (array $m): string => Str::ascii($m[0]), $text);

        return Str::of($text)->lower()->replaceMatches('/[^\p{L}\p{N}]+/u', ' ')->trim()->toString();
    }
}
