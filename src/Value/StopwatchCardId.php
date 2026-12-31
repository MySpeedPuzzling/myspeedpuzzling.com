<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The id of a stopwatch's card on the lock screen, the same in the page (assets/live_card.js), the apps and our pushes
 */
final readonly class StopwatchCardId
{
    private const string PREFIX = 'stopwatch-';

    public static function of(string $stopwatchId): string
    {
        return self::PREFIX . strtolower($stopwatchId);
    }

    /**
     * @return null|string null for a card of another kind
     */
    public static function stopwatchIdOf(string $cardId): null|string
    {
        return preg_match('/^stopwatch-([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/D', $cardId, $match) === 1 ? $match[1] : null;
    }
}
