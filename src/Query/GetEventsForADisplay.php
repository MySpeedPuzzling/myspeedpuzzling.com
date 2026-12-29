<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionDisplay;
use SpeedPuzzling\Web\Results\EventForADisplay;

/**
 * "Use at another event" (displays.md): the coming events a player may edit besides the display's own, drafts included -
 * those of the same series first, then of the same organization, then the others, each the nearest first and those
 * without a date last. An admin gets the ones of the same series or organization besides their own, as in
 * GetDisplaysOfOtherEvents.
 */
readonly final class GetEventsForADisplay
{
    private const int LIMIT = 50;

    public function __construct(
        private Connection $database,
        private GetCompetitionPermissions $getCompetitionPermissions,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Whether "Use at another event" is offered at all - without a statement of its own
     */
    public function hasOther(string $competitionId, string $playerId, bool $isAdmin): bool
    {
        return $isAdmin || $this->otherIds($competitionId, $playerId) !== [];
    }

    /**
     * @return list<EventForADisplay>
     */
    public function besides(string $competitionId, string $playerId, bool $isAdmin): array
    {
        $ids = $this->otherIds($competitionId, $playerId);

        if ($ids === [] && $isAdmin === false) {
            return [];
        }

        // 2 = the same series, 1 = the same organization, as in GetDisplaysOfOtherEvents
        $closeness = 'CASE WHEN c.series_id = s.series_id THEN 2 WHEN COALESCE(c.organization_id, cs.organization_id) = s.organization_id THEN 1 ELSE 0 END';

        /** @var list<array{id: string, name: string, series_name: null|string, date_from: null|string, is_draft: bool, is_full: bool}> $rows */
        $rows = $this->database->executeQuery(
            <<<SQL
SELECT
    c.id, c.name, cs.name AS series_name, c.date_from,
    c.is_draft OR COALESCE(cs.is_draft, false) AS is_draft,
    (SELECT COUNT(*) FROM competition_display d WHERE d.competition_id = c.id) >= :max AS is_full
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
CROSS JOIN (
    SELECT source.series_id, COALESCE(source.organization_id, source_series.organization_id) AS organization_id
    FROM competition source
    LEFT JOIN competition_series source_series ON source_series.id = source.series_id
    WHERE source.id = :competitionId
) s
WHERE c.id <> :competitionId
    AND (c.date_from IS NULL OR COALESCE(c.date_to, c.date_from)::date >= :today)
    AND (c.id IN (:ids) OR (:isAdmin AND {$closeness} > 0))
ORDER BY {$closeness} DESC, c.date_from NULLS LAST, c.name, c.id
LIMIT :limit
SQL,
            [
                'competitionId' => $competitionId,
                'ids' => $ids,
                'isAdmin' => $isAdmin,
                'today' => $this->clock->now()->format('Y-m-d'),
                'max' => CompetitionDisplay::MAX_PER_COMPETITION,
                'limit' => self::LIMIT,
            ],
            ['ids' => ArrayParameterType::STRING, 'isAdmin' => 'boolean'],
        )->fetchAllAssociative();

        return array_map(static fn (array $row): EventForADisplay => new EventForADisplay(
            competitionId: $row['id'],
            name: $row['name'],
            seriesName: $row['series_name'],
            dateFrom: $row['date_from'] !== null ? new DateTimeImmutable($row['date_from']) : null,
            isDraft: $row['is_draft'],
            isFull: $row['is_full'],
            copyId: Uuid::uuid7()->toString(),
        ), $rows);
    }

    /**
     * @return list<string>
     */
    private function otherIds(string $competitionId, string $playerId): array
    {
        return array_values(array_diff($this->getCompetitionPermissions->forPlayer($playerId)->editableCompetitionIds(), [strtolower($competitionId)]));
    }
}
