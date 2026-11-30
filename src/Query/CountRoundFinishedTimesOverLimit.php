<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Entity\CompetitionRound;

/**
 * The finished times linked to a round, and how many of them a time limit would put over it - the typo guard of a time
 * limit a player types for a round that has none (RoundTimeLimitFromResult, docs/features/competitions-management/
 * unfinished-results-plan.md "Typed time limit"). Counts what the round page ranks: finished times (no pieces placed, no
 * relay share), never a suspicious one (it is neither counted nor timed anywhere).
 */
readonly final class CountRoundFinishedTimesOverLimit
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array{finished: int, over: int}
     */
    public function forRound(CompetitionRound $round, int $minutesLimit, null|string $exceptTimeId = null): array
    {
        /** @var array{finished: int|string, over: int|string} $counts */
        $counts = $this->database->fetchAssociative(
            <<<SQL
SELECT COUNT(*) AS finished,
    COUNT(*) FILTER (WHERE pst.seconds_to_solve > :limitSeconds) AS over
FROM puzzle_solving_time pst
WHERE pst.competition_round_id = :roundId
    AND pst.seconds_to_solve IS NOT NULL
    AND pst.pieces_placed IS NULL
    AND pst.relay_result_id IS NULL
    AND pst.suspicious = false
    AND pst.id IS DISTINCT FROM CAST(:exceptTimeId AS UUID)
SQL,
            [
                'roundId' => $round->id->toString(),
                'limitSeconds' => $minutesLimit * 60,
                // The result being saved (an edit from finished to unfinished is still finished in the database)
                'exceptTimeId' => $exceptTimeId,
            ],
        );

        return ['finished' => (int) $counts['finished'], 'over' => (int) $counts['over']];
    }
}
