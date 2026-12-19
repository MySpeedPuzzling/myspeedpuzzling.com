<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\League\LeagueLock;

/**
 * Which league division each listed event division is (moving-divisions.md Part 1, the divisions page's "Liga 1 →
 * [Liga 1 ▾]"): event division id => league division id, null = none. Only divisions of events holding a night of the
 * league; the event divisions not listed keep their mapping. Writes only `league_division_event_division`.
 */
readonly final class SetLeagueEventDivisions implements SerializedByLock
{
    /**
     * @param array<string, null|string> $divisions event division id => league division id (null = mapped to none)
     */
    public function __construct(
        public string $leagueId,
        public array $divisions,
    ) {
    }

    public function lockKey(): string
    {
        return LeagueLock::key($this->leagueId);
    }
}
