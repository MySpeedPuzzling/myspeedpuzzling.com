<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\EventDeletionFacts;
use SpeedPuzzling\Web\Services\OfficialResultsGuard;

/**
 * What goes with an event that is deleted (DeleteCompetitionHandler) - its organiser's question names it. One statement;
 * organiser pages only, the caller has checked COMPETITION_DELETE.
 */
readonly final class GetEventDeletionFacts
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function of(string $competitionId): EventDeletionFacts
    {
        $entryHoldsData = OfficialResultsGuard::sqlEntryHoldsOfficialData('cpr');
        $teamHoldsData = OfficialResultsGuard::sqlEntryHoldsOfficialData('ct');

        $query = <<<SQL
SELECT
    (SELECT COUNT(*) FROM competition_round cr WHERE cr.competition_id = :competitionId) AS rounds,
    (SELECT COUNT(*) FROM competition_participant cp WHERE cp.competition_id = :competitionId) AS people,
    (EXISTS (
        SELECT 1 FROM competition_participant_round cpr
        INNER JOIN competition_round cr ON cr.id = cpr.round_id
        WHERE cr.competition_id = :competitionId AND {$entryHoldsData}
    ) OR EXISTS (
        SELECT 1 FROM competition_team ct
        INNER JOIN competition_round cr ON cr.id = ct.round_id
        WHERE cr.competition_id = :competitionId AND {$teamHoldsData}
    )) AS results
SQL;

        /** @var array{rounds: int, people: int, results: bool} $row */
        $row = $this->database->executeQuery($query, ['competitionId' => $competitionId])->fetchAssociative();

        return new EventDeletionFacts(
            rounds: $row['rounds'],
            people: $row['people'],
            hasResults: $row['results'],
        );
    }
}
