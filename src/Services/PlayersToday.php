<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetPlayerTimezone;

/**
 * Which day it is for the player a page is about, whoever looks: where their running month ends and what is still to come. In
 * Auckland the 1st begins half a day before UTC's, in Los Angeles the last evening of a month is not over yet
 * (docs/features/player-timezone.md).
 */
readonly final class PlayersToday
{
    public function __construct(
        private GetPlayerTimezone $getPlayerTimezone,
        private ClockInterface $clock,
    ) {
    }

    /**
     * What their calendar and clock say, written in UTC as the days of results are stored (`finished_at`, never converted): to
     * compare with those days, never with a moment. UTC's own while neither their time zone nor their country is known
     */
    public function of(string $playerId): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');
        $there = $this->clock->now()->setTimezone($this->getPlayerTimezone->of($playerId) ?? $utc);

        return new DateTimeImmutable($there->format('Y-m-d H:i:s.u'), $utc);
    }
}
