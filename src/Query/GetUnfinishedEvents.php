<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\UnfinishedWizard;

/**
 * The draft events a player may edit (GetCompetitionPermissions) that the creation wizard can continue: one-time events
 * only (an edition is set up by its series' wizard, a league's night by the league's) whose day is not over. Organiser tooling for the player's own drafts.
 */
readonly final class GetUnfinishedEvents
{
    public function __construct(
        private Connection $database,
        private GetCompetitionPermissions $getCompetitionPermissions,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<UnfinishedWizard>
     */
    public function forPlayer(string $playerId): array
    {
        $ids = $this->getCompetitionPermissions->forPlayer($playerId)->editableCompetitionIds();

        if ($ids === []) {
            return [];
        }

        $query = <<<SQL
SELECT c.id::text AS id, c.name, c.date_from
FROM competition c
WHERE c.id IN (:ids)
    AND c.is_draft
    AND c.series_id IS NULL
    AND c.rejected_at IS NULL
    AND NOT EXISTS (
        SELECT 1 FROM league_week_round lwr
        INNER JOIN competition_round cr ON cr.id = lwr.round_id
        WHERE cr.competition_id = c.id
    )
    AND (c.date_from IS NULL OR COALESCE(c.date_to, c.date_from) >= :yesterday)
ORDER BY c.created_at DESC NULLS LAST, c.id DESC
SQL;

        /** @var list<array{id: string, name: string, date_from: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            $query,
            // Wherever the event is, its day may still go on
            ['ids' => $ids, 'yesterday' => $this->clock->now()->modify('-1 day')->format('Y-m-d')],
            ['ids' => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $row): UnfinishedWizard => new UnfinishedWizard(
            kind: UnfinishedWizard::EVENT,
            id: $row['id'],
            name: $row['name'],
            day: $row['date_from'] !== null ? new DateTimeImmutable($row['date_from']) : null,
        ), $rows);
    }
}
