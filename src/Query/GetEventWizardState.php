<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Results\EventWizardState;

/**
 * One statement, for one event or several: what the event creation wizard needs to know about an event to find its path
 * and its steps' state (EventWizardSteps). Plain DBAL on purpose: it also answers after a failed insert closed the entity manager (two submits
 * of the same new page at once). Organiser tooling - the callers check COMPETITION_EDIT; a draft (`is_draft`) is what the wizard
 * works on, a published event is sent to its edit page.
 */
readonly final class GetEventWizardState
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @throws CompetitionNotFound
     */
    public function of(string $competitionId): EventWizardState
    {
        return $this->ofMany([$competitionId])[strtolower($competitionId)] ?? throw new CompetitionNotFound();
    }

    /**
     * @param list<string> $competitionIds
     *
     * @return array<string, EventWizardState> by the event's id
     */
    public function ofMany(array $competitionIds): array
    {
        $competitionIds = array_values(array_filter($competitionIds, Uuid::isValid(...)));

        if ($competitionIds === []) {
            return [];
        }

        $query = <<<SQL
SELECT
    c.id::text AS id,
    c.name,
    c.is_draft,
    c.added_by_player_id::text AS added_by_player_id,
    c.series_id IS NOT NULL AS is_edition,
    (SELECT COUNT(*) FROM competition_round cr WHERE cr.competition_id = c.id) AS rounds_count,
    (SELECT MIN(cr.id::text) FROM competition_round cr WHERE cr.competition_id = c.id) AS first_round_id,
    (SELECT COUNT(*) FROM competition_round_puzzle crp JOIN competition_round cr ON cr.id = crp.round_id WHERE cr.competition_id = c.id) AS puzzles_count,
    (
        c.registration_managed
        OR c.registration_link IS NOT NULL
        OR c.results_link IS NOT NULL
        OR c.competitor_pages
        OR c.qr_tag_mode IS NOT NULL
        OR EXISTS (SELECT 1 FROM competition_referee r WHERE r.competition_id = c.id)
        OR EXISTS (SELECT 1 FROM competition_display d WHERE d.competition_id = c.id)
        OR EXISTS (SELECT 1 FROM online_round o INNER JOIN competition_round cr ON cr.id = o.round_id WHERE cr.competition_id = c.id)
        OR EXISTS (SELECT 1 FROM competition_standing s WHERE s.competition_id = c.id)
        OR EXISTS (SELECT 1 FROM competition_round cr WHERE cr.competition_id = c.id AND cr.table_labels IS NOT NULL)
    ) AS extras_on,
    (SELECT COUNT(*) FROM competition_round cr WHERE cr.competition_id = c.id AND NOT EXISTS (SELECT 1 FROM competition_round_puzzle crp WHERE crp.round_id = cr.id)) AS rounds_without_puzzle,
    (c.event_types <> '[]'::jsonb AND NOT c.event_types @> '["competition"]'::jsonb) AS calendar_event
FROM competition c
WHERE c.id IN (:competitionIds)
SQL;

        /** @var list<array{id: string, name: string, is_draft: bool, added_by_player_id: null|string, is_edition: bool, rounds_count: int|string, first_round_id: null|string, puzzles_count: int|string, extras_on: bool, rounds_without_puzzle: int|string, calendar_event: bool}> $rows */
        $rows = $this->database->executeQuery($query, ['competitionIds' => $competitionIds], ['competitionIds' => ArrayParameterType::STRING])->fetchAllAssociative();
        $states = [];

        foreach ($rows as $row) {
            $roundsCount = (int) $row['rounds_count'];
            $states[$row['id']] = new EventWizardState(
                competitionId: $row['id'],
                isDraft: (bool) $row['is_draft'],
                isEdition: (bool) $row['is_edition'],
                roundsCount: $roundsCount,
                singleRoundId: $roundsCount === 1 ? $row['first_round_id'] : null,
                roundPuzzlesCount: (int) $row['puzzles_count'],
                addedByPlayerId: $row['added_by_player_id'],
                extrasOn: (bool) $row['extras_on'],
                roundsWithoutPuzzle: (int) $row['rounds_without_puzzle'],
                calendarEvent: (bool) $row['calendar_event'],
                name: $row['name'],
            );
        }

        return $states;
    }
}
