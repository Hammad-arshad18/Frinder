<?php

namespace App\Services;

/**
 * Cheap heuristics for chat and profile safety.
 *
 * Contact details (link, email, phone) and abuse are the original checks. The scam checks
 * look for the two moves almost every romance scam makes: getting you off the app
 * (`off_platform`) and getting money out of you (`money`, `crypto_address`).
 *
 * Flagged messages are still delivered. The sender gets a warning, the recipient gets a
 * safety notice under the message, and TrustService counts the pattern across conversations.
 */
class ContentFilter
{
    /** Kept short and obvious on purpose; extend from moderation data, not guesses. */
    private const BLOCKLIST = ['fuck you', 'kill yourself', 'kys', 'whore', 'slut', 'retard', 'faggot', 'nigger'];

    /** Phrases, not single words: "trading" or "invest" alone are too common in normal chat. */
    private const MONEY = [
        'bitcoin', 'btc', 'crypto', 'usdt', 'ethereum', 'binance', 'forex', 'trading platform', 'trading account',
        'investment platform', 'investment opportunity', 'double your money', 'guaranteed profit', 'mining pool',
        'gift card', 'giftcard', 'itunes card', 'steam card', 'google play card', 'western union', 'moneygram',
        'wire transfer', 'wire me', 'cash app', 'cashapp', 'venmo me', 'zelle me', 'paypal me', 'send me money',
        'send money', 'lend me', 'loan me', 'need money', 'need some money', 'bank details', 'bank account number',
        'customs fee', 'hospital bill', 'pay for my ticket', 'visa fee', 'sugar daddy', 'sugar baby',
    ];

    private const OFF_PLATFORM = [
        'whatsapp', 'whats app', 'telegram', 'snapchat', 'my snap', 'snap me', 'add me on', 'kik', 'wechat',
        'line id', 'hangouts', 'google chat', 'signal app', 'text me on', 'text me at', 'call me on', 'my number is',
        'message me on', 'rarely use this app', 'not often on here',
        'not active here', 'leaving this app', 'deleting this app',
    ];

    /** @return list<string> reasons, empty when clean */
    public function inspect(string $text): array
    {
        $reasons = [];
        $lower = mb_strtolower($text);

        if (preg_match('~(https?://|www\.)\S+|\b[a-z0-9-]+\.(com|net|org|io|me|ly|app|link)\b~i', $text)) {
            $reasons[] = 'link';
        }

        if (preg_match('~[\w.+-]+@[\w-]+\.[\w.]+~', $text)) {
            $reasons[] = 'email';
        }

        if (preg_match('~(?:\+?\d[\s().-]?){9,}~', $text)) {
            $reasons[] = 'phone';
        }

        foreach (self::BLOCKLIST as $word) {
            if (preg_match('~\b'.preg_quote($word, '~').'\b~u', $lower)) {
                $reasons[] = 'abuse';
                break;
            }
        }

        if ($this->containsAny($lower, self::MONEY)) {
            $reasons[] = 'money';
        }

        // Bitcoin (legacy + bech32) and Ethereum-style addresses.
        if (preg_match('~\b(bc1[a-z0-9]{25,60}|[13][a-km-zA-HJ-NP-Z1-9]{25,34}|0x[a-fA-F0-9]{40})\b~', $text)) {
            $reasons[] = 'crypto_address';
        }

        if ($this->containsAny($lower, self::OFF_PLATFORM)) {
            $reasons[] = 'off_platform';
        }

        return $reasons;
    }

    /** Things that must never be printed on a profile: anyone can read it, including scrapers. */
    public function profileProblems(string $text): array
    {
        return array_values(array_intersect($this->inspect($text), ['link', 'email', 'phone', 'crypto_address', 'abuse']));
    }

    /** The notice the recipient sees under a flagged message, or null when there's nothing to say. */
    public static function noticeFor(array $flags): ?string
    {
        if (array_intersect($flags, ['money', 'crypto_address'])) {
            return 'This mentions money. Never send money, gift cards or crypto to someone you haven\'t met in person.';
        }

        if (array_intersect($flags, ['off_platform', 'phone', 'email', 'link'])) {
            return 'Moving to another app early is a common scam tactic. Keep chatting on Frinder until you trust them.';
        }

        return null;
    }

    /** Lower-cased, digits and punctuation removed: catches the same script sent to many people. */
    public static function fingerprint(string $text): string
    {
        $normal = preg_replace('~[^\p{L}\s]+~u', '', mb_strtolower($text)) ?? '';

        return trim(preg_replace('~\s+~u', ' ', $normal) ?? '');
    }

    /** @param list<string> $phrases */
    private function containsAny(string $lower, array $phrases): bool
    {
        foreach ($phrases as $phrase) {
            if (preg_match('~(?<![\p{L}\d])'.preg_quote($phrase, '~').'(?![\p{L}\d])~u', $lower)) {
                return true;
            }
        }

        return false;
    }
}
