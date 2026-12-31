<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The id of a competition round's card on the lock screen, the same for everybody in the round
 */
final readonly class RoundCardId
{
    private const string PREFIX = 'round-';

    public static function of(string $roundId): string
    {
        return self::PREFIX . strtolower($roundId);
    }

    /**
     * @return null|string null for a card of another kind
     */
    public static function roundIdOf(string $cardId): null|string
    {
        return preg_match('/^round-([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})$/D', $cardId, $match) === 1 ? $match[1] : null;
    }
}
