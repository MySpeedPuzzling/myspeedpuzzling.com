<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The text of a comment on a result (docs/features/home-feed/phase-4-comments.md "Text"): plain text, trimmed, control
 * characters except a new line removed, runs of blank lines collapsed to one, at most MAX_LENGTH characters. Stored as
 * typed and printed with Twig auto-escape + nl2br - never |raw.
 */
readonly final class ResultCommentText
{
    public const int MAX_LENGTH = 1000;

    private function __construct(
        public string $value,
    ) {
    }

    /**
     * Null when nothing is left after normalising, or when it is too long
     */
    public static function tryFrom(string $typed): null|self
    {
        $text = self::normalise($typed);

        if ($text === '' || mb_strlen($text) > self::MAX_LENGTH) {
            return null;
        }

        return new self($text);
    }

    public static function normalise(string $typed): string
    {
        // Invalid UTF-8 never reaches the database
        if (mb_check_encoding($typed, 'UTF-8') === false) {
            $typed = mb_convert_encoding($typed, 'UTF-8', 'UTF-8');
        }

        $text = str_replace(["\r\n", "\r"], "\n", $typed);
        // Control characters (C0 except the new line, DEL, C1) and the invisible direction overrides
        $text = (string) preg_replace('/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
        // Trailing spaces per line, then 3+ new lines (2+ blank lines) become one blank line
        $text = (string) preg_replace('/[ \t]+\n/u', "\n", $text);
        $text = (string) preg_replace("/\n{3,}/u", "\n\n", $text);

        return trim($text);
    }

    public static function isTooLong(string $typed): bool
    {
        return mb_strlen(self::normalise($typed)) > self::MAX_LENGTH;
    }
}
