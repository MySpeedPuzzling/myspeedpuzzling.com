<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\RoundResults;

use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Where a player goes right after they connected to a name of an event themselves - the claim slip, "This is me" on a
 * competitor page, the join page: to their official times when there is one to add (OwnOfficialTimes), else where that
 * way has always led. The results are published by then more often than not, and the bell for them rang before anybody
 * was connected.
 */
readonly final class PageAfterConnecting
{
    public function __construct(
        private OwnOfficialTimes $ownOfficialTimes,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function url(string $competitionId, string $playerId, string $otherwise): string
    {
        $times = $this->ownOfficialTimes->ofCompetition($competitionId, $playerId);

        return $times !== null && $times->countToAdd() > 0
            ? $this->urlGenerator->generate('own_official_times', ['competitionId' => $competitionId])
            : $otherwise;
    }
}
