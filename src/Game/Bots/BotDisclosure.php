<?php

/**
 * V0Game — https://www.voidverse.net
 * Author: Abraxis <dev@voidverse.net>
 * Built on pr0game, SteemNova and 2Moons; see LICENSE and README credits.
 */

declare(strict_types=1);

namespace App\Game\Bots;

/**
 * AI disclosure of bot-written texts (universe setting `bots_ai_disclosure`). `marked`: LLM texts get a visible robot prefix and the bot
 * admits being computer-controlled when asked; `honest`: no prefix, but the bot admits it; `human`: stay in character (only outside the EU).
 * Pure: no database, no state. Locally generated texts are never marked, only text an LLM wrote.
 */
final class BotDisclosure
{
    public const MARKED = 'marked';
    public const HONEST = 'honest';
    public const HUMAN = 'human';

    public const MODES = [self::MARKED, self::HONEST, self::HUMAN];

    public const MARKER = "\u{1F916} ";

    /** The mode for a raw config value; anything unknown (or missing) is the safe default `marked`. */
    public static function normalize(mixed $value): string
    {
        $value = is_string($value) ? strtolower(trim($value)) : '';

        return in_array($value, self::MODES, true) ? $value : self::MARKED;
    }

    /** Whether the bot may (and must, when asked) admit to being computer-controlled: every mode except `human`. */
    public static function admits(string $mode): bool
    {
        return self::normalize($mode) !== self::HUMAN;
    }

    /**
     * Finalises an LLM-written text: in `marked` the marker is prepended (once) and the text cut so marker plus text stay within `$maxLen`
     * characters (0 = no limit); in the other modes the text is returned unchanged. Call only for LLM output, never for canned text.
     */
    public static function mark(string $text, string $mode, int $maxLen = 0): string
    {
        if (self::normalize($mode) !== self::MARKED || $text === '') {
            return $text;
        }
        $text = ltrim(preg_replace('/^(?:\x{1F916}\s*)+/u', '', $text) ?? $text);
        if ($maxLen > 0) {
            $text = rtrim(mb_substr($text, 0, max(1, $maxLen - mb_strlen(self::MARKER))));
        }

        return self::MARKER . $text;
    }
}
