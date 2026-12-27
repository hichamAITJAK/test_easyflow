<?php

namespace App\Services\Operations\WhatsApp;

use App\Enums\WhatsAppAutomationTrigger;
use App\Models\WhatsAppAccount;
use App\Models\WhatsAppAutomation;

/**
 * Which keyword automation a customer's message starts (PRD 13.6). Whole
 * words only, so "non" is never found in "annonce"; accents, capitals and
 * the spellings of the Arabic alef do not matter.
 */
class WhatsAppKeywordMatcher
{
    public const MODES = ['contains', 'exact', 'starts'];

    /** The narrower the rule, the better the match. */
    private const RANK = ['exact' => 3, 'starts' => 2, 'contains' => 1];

    /** "و", "ب", "ال"... are written attached to the word that follows. */
    private const ARABIC_PREFIX = '(?:[وف]?(?:ال|بال|لل|[بلك])?)';

    /**
     * One automation at most: the narrowest rule wins, then the longest
     * keyword, then the oldest automation.
     *
     * @return array{automation: WhatsAppAutomation, keyword: string}|null
     */
    public function find(WhatsAppAccount $account, string $text): ?array
    {
        $best = null;
        $bestScore = [0, 0];

        $automations = WhatsAppAutomation::withoutGlobalScopes()
            ->where('business_id', $account->business_id)
            ->where('whatsapp_account_id', $account->id)
            ->where('trigger', WhatsAppAutomationTrigger::MESSAGE_RECEIVED->value)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        foreach ($automations as $automation) {
            $rule = $automation->node((string) $automation->triggerNodeId())['data'] ?? [];
            $mode = (string) ($rule['match'] ?? '');

            foreach ($rule['keywords'] ?? [] as $keyword) {
                $score = [self::RANK[$mode] ?? 0, mb_strlen(self::normalize((string) $keyword))];

                if ($score > $bestScore && $this->matches($text, (string) $keyword, $mode)) {
                    $best = ['automation' => $automation, 'keyword' => (string) $keyword];
                    $bestScore = $score;
                }
            }
        }

        return $best;
    }

    public function matches(string $text, string $keyword, string $mode): bool
    {
        $text = self::normalize($text);
        $keyword = self::normalize($keyword);

        if ($text === '' || $keyword === '') {
            return false;
        }

        $word = (preg_match('/^\p{Arabic}/u', $keyword) === 1 ? self::ARABIC_PREFIX : '').preg_quote($keyword, '/');

        return match ($mode) {
            'exact' => $text === $keyword,
            'starts' => preg_match("/^{$word}(?: |$)/u", $text) === 1,
            'contains' => preg_match("/(?:^| ){$word}(?: |$)/u", $text) === 1,
            default => false,
        };
    }

    public static function normalize(string $text): string
    {
        // Vowel marks and the stretching line, then one spelling per letter.
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $text);
        $text = strtr($text, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ى' => 'ي', 'ة' => 'ه']);

        return WhatsAppOptoutService::normalize($text);
    }
}
