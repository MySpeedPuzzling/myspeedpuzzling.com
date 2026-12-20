<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * A night's day or start time typed on the league's weeks page that cannot be saved (LeagueNightStarts): no date that
 * exists, no time that can be read, or a time the clocks skip or repeat that day at the night's place. Said on the
 * night, nothing written.
 */
final class LeagueNightStartRefused extends \Exception
{
    public const string DAY = 'day';
    public const string TIME = 'time';
    public const string CLOCK_CHANGE = 'clock_change';

    /**
     * @param self::DAY|self::TIME|self::CLOCK_CHANGE $reason
     */
    public function __construct(
        public readonly string $roundId,
        public readonly string $reason,
    ) {
        parent::__construct(sprintf('Night %s: its start cannot be saved (%s).', $roundId, $reason));
    }
}
