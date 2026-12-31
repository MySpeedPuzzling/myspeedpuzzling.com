<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\LiveCard;

/**
 * Times and long names as every card on the lock screen writes them
 */
final readonly class LiveCardText
{
    // The whole card stays under 3 KB, also in Japanese
    private const int MAX_TITLE = 120;

    // 45:12, 1:21:05
    public static function time(int $seconds): string
    {
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $hours > 0 ? sprintf('%d:%02d:%02d', $hours, $minutes, $seconds % 60) : sprintf('%d:%02d', $minutes, $seconds % 60);
    }

    public static function shortened(string $text): string
    {
        return mb_strlen($text) > self::MAX_TITLE ? mb_substr($text, 0, self::MAX_TITLE - 1) . '…' : $text;
    }
}
