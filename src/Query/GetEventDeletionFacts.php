<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\EventDeletionFacts;
use SpeedPuzzling\Web\Services\OfficialResultsGuard;

/**
 * What goes with an event that is deleted (DeleteCompetitionHandler) - its organiser's question names it. One statement,
 * however many events; organiser pages only, the caller has checked COMPETITION_DELETE.
 */
readonly final class GetEventDeletionFacts
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function of(string $competitionId): EventDeletionFacts
    {
        return $this->ofEvents([$competitionId])[$competitionId] ?? new EventDeletionFacts();
    }

    /**
     * @param list<string> $competitionIds
     *
     * @return array<string, EventDeletionFacts> by the event's id
     */
    public function ofEvents(array $competitionIds): array
    {
        if ($competitionIds === []) {
            return [];
        }

        $entryHoldsData = OfficialResultsGuard::sqlEntryHoldsOfficialData('cpr');
        $teamHoldsData = OfficialResultsGuard::sqlEntryHoldsOfficialData('ct');

        $query = <<<SQL
WITH held AS (
    SELECT cr.competition_id, cr.results_published_at
    FROM competition_round cr
    WHERE cr.competition_id IN (:ids) AND (
        EXISTS (SELECT 1 FROM competition_participant_round cpr WHERE cpr.round_id = cr.id AND {$entryHoldsData})
        OR EXISTS (SELECT 1 FROM competition_team ct WHERE ct.round_id = cr.id AND {$teamHoldsData})
    )
)
SELECT c.id,
    (SELECT COUNT(*) FROM competition_round cr WHERE cr.competition_id = c.id) AS rounds,
    (SELECT COUNT(*) FROM competition_participant cp WHERE cp.competition_id = c.id) AS people,
    EXISTS (SELECT 1 FROM held WHERE held.competition_id = c.id) AS results,
    EXISTS (SELECT 1 FROM held WHERE held.competition_id = c.id AND held.results_published_at IS NOT NULL) AS published
FROM competition c
WHERE c.id IN (:ids)
SQL;

        /** @var list<array{id: string, rounds: int, people: int, results: bool, published: bool}> $rows */
        $rows = $this->database
            ->executeQuery($query, ['ids' => $competitionIds], ['ids' => ArrayParameterType::STRING])
            ->fetchAllAssociative();

        $facts = [];

        foreach ($rows as $row) {
            $facts[$row['id']] = new EventDeletionFacts(
                rounds: $row['rounds'],
                people: $row['people'],
                hasResults: $row['results'],
                hasPublishedResults: $row['published'],
            );
        }

        return $facts;
    }
}
