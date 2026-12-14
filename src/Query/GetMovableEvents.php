<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\MoveEventsToSeries;
use SpeedPuzzling\Web\Results\MovableEvent;

/**
 * "Add existing events" of a series (docs/features/organizations/README.md "Restructuring tools"): the one-time events the
 * player may edit (GetCompetitionPermissions), never a rejected one (RejectedEventNotMovable). Organiser tooling for the
 * player's own rows - their drafts are listed and tagged.
 */
readonly final class GetMovableEvents
{
    private const string MOVABLE = 'c.id IN (:ids) AND c.series_id IS NULL AND c.rejected_at IS NULL';

    public function __construct(
        private Connection $database,
        private GetCompetitionPermissions $getCompetitionPermissions,
    ) {
    }

    public function hasAny(string $playerId): bool
    {
        $ids = $this->getCompetitionPermissions->forPlayer($playerId)->editableCompetitionIds();

        return $ids !== [] && $this->database->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM competition c WHERE ' . self::MOVABLE . ')',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        ) === true;
    }

    /**
     * The latest date first, undated ones on top (being prepared) - at most what one move takes
     *
     * @return list<MovableEvent>
     */
    public function forPlayer(string $playerId): array
    {
        $ids = $this->getCompetitionPermissions->forPlayer($playerId)->editableCompetitionIds();

        if ($ids === []) {
            return [];
        }

        $movable = self::MOVABLE;
        $roundDay = SeriesEditionMatch::sqlRoundLocalDay('cr');

        /** @var list<array{id: string, name: string, is_draft: bool, day: null|string, rounds_count: int}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT c.id::text AS id, c.name, c.is_draft, COALESCE(CAST(c.date_from AS DATE), rounds.first_day)::text AS day, rounds.rounds_count
FROM competition c
LEFT JOIN LATERAL (
    SELECT COUNT(*) AS rounds_count, MIN({$roundDay}) AS first_day
    FROM competition_round cr
    WHERE cr.competition_id = c.id
) rounds ON true
WHERE {$movable}
ORDER BY COALESCE(CAST(c.date_from AS DATE), rounds.first_day) DESC NULLS FIRST, c.name, c.id
LIMIT :limit
SQL,
            ['ids' => $ids, 'limit' => MoveEventsToSeries::MAX],
            ['ids' => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $row): MovableEvent => new MovableEvent(
            competitionId: $row['id'],
            name: $row['name'],
            date: $row['day'] !== null ? new DateTimeImmutable($row['day']) : null,
            roundsCount: $row['rounds_count'],
            isDraft: $row['is_draft'],
        ), $rows);
    }
}
