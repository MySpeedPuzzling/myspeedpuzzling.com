<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetYearRecapState;
use SpeedPuzzling\Web\Results\Puzzled\RecapState;

/**
 * The one staleness rule of "Puzzled" recaps and community snapshots (docs/features/puzzled-2026.md):
 *
 * - nothing stored yet, or stored by another RecapFacts::VERSION: stale - always, also after the freeze;
 * - until the freeze (January 16 of the next year, 00:00 UTC - Puzzled runs through 15 January, Jan 2026-12-19):
 *   stale once 24 hours old - a player's recap also as soon
 *   as they added a result of their own after it was computed (the story tells a new result at once: "every puzzle you
 *   add by 15 January", the invitation of a year without a solve yet, Jan 2026-12-19);
 * - from the freeze on the year is final: a recap computed at or after the freeze moment never changes again; one
 *   computed before it is recomputed once (it misses the results added late, back-dated into the year).
 */
readonly final class RecapFreshness
{
    public const int MAX_AGE_HOURS = 24;

    public function __construct(
        private ClockInterface $clock,
        private GetYearRecapState $getYearRecapState,
    ) {
    }

    public function isPlayerRecapStale(string $playerId, int $year): bool
    {
        $state = $this->getYearRecapState->ofPlayer($playerId, $year);

        if ($state === null || $this->isStale($state, $year)) {
            return true;
        }

        return $this->clock->now() < self::freezesAt($year)
            && $this->getYearRecapState->hasResultTrackedAfter($playerId, $state->computedAt);
    }

    public function isCommunityStale(int $year): bool
    {
        return $this->isStale($this->getYearRecapState->ofCommunity($year), $year);
    }

    public function isStale(null|RecapState $state, int $year): bool
    {
        if ($state === null || $state->factsVersion !== RecapFacts::VERSION) {
            return true;
        }

        $now = $this->clock->now();
        $freezesAt = self::freezesAt($year);

        if ($now >= $freezesAt) {
            return $state->computedAt < $freezesAt;
        }

        return $state->computedAt <= $now->modify(sprintf('-%d hours', self::MAX_AGE_HOURS));
    }

    public static function freezesAt(int $year): DateTimeImmutable
    {
        return new DateTimeImmutable(sprintf('%04d-01-16 00:00:00', $year + 1), new DateTimeZone('UTC'));
    }
}
