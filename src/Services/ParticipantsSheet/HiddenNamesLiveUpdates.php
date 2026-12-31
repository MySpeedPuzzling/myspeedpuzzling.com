<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantsSheet;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Query\GetRankingRounds;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Standings\PublicStandingSnapshots;

/**
 * A name was hidden from the public or shown again (docs/features/competitions-management/hidden-names.md): cached public
 * answers are read anew at once. A league's own answers are keyed by its events' standings; a ranking over time names people
 * of events that are not its members, so it is told by itself. Called after the commit.
 */
readonly final class HiddenNamesLiveUpdates
{
    public function __construct(
        private PublicStandingSnapshots $publicStandingSnapshots,
        private GetRankingRounds $getRankingRounds,
        private LeagueLiveUpdates $leagueLiveUpdates,
        private LoggerInterface $logger,
    ) {
    }

    public function changed(string $competitionId): void
    {
        $this->publicStandingSnapshots->changed($competitionId);

        try {
            $rankings = $this->getRankingRounds->rankingsOfRounds($this->getRankingRounds->soloRoundsOf($competitionId));

            foreach (array_unique(array_column($rankings, 'leagueId')) as $leagueId) {
                $this->leagueLiveUpdates->changed($leagueId);
            }
        } catch (\Throwable $exception) {
            // The name is saved; a ranking's cached answer ends by itself within a minute
            $this->logger->warning('Could not tell the rankings over time that a name was hidden or shown', [
                'competition_id' => $competitionId,
                'exception' => $exception,
            ]);
        }
    }
}
