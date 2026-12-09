<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;

/**
 * Whether a player has a "Puzzled" year at all (docs/features/puzzled-2026.md "Who gets a story"): at least one solve
 * of the year - the same person-results and the same `is_solve` as the story's tier (YearRecapPersonResults,
 * PuzzledTier::fromSolves()), so a player let in here never lands on a story without a solve. A year with only
 * unfinished, suspicious or secret-puzzle results has none. One EXISTS: it stops at the first solve.
 */
readonly final class HasYearInPuzzles
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(string $playerId, int $year): bool
    {
        $personResults = YearRecapPersonResults::sqlOfPlayer();

        $exists = $this->database->executeQuery(
            <<<SQL
SELECT EXISTS (
    SELECT 1 FROM ({$personResults}) AS person_result WHERE person_result.is_solve
)
SQL,
            [
                'playerId' => $playerId,
                'yearStart' => sprintf('%04d-01-01 00:00:00', $year),
                'yearEnd' => sprintf('%04d-01-01 00:00:00', $year + 1),
                'now' => $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            ],
        )->fetchOne();

        return $exists === true;
    }
}
