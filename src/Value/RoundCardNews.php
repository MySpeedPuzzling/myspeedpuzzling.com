<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Why a round's card is sent
 */
enum RoundCardNews: string
{
    // With "Your round starts soon"
    case Reminder = 'reminder';
    // The round has started: also to a phone that missed the first one
    case Started = 'started';
    // The clock was moved, stopped or set back, or the results are out
    case Clock = 'clock';
    // A count, a table, a name: no hurry
    case Details = 'details';
    case Over = 'over';

    /**
     * It brings a card to a phone without one
     */
    public function starts(): bool
    {
        return $this === self::Reminder || $this === self::Started;
    }
}
