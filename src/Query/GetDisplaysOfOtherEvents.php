<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\DisplayOfAnotherEvent;
use SpeedPuzzling\Web\Results\DisplaysOfOtherEvents;
use SpeedPuzzling\Web\Value\DisplayKind;

/**
 * "Use a display from another event" (displays.md): the displays of the other events a player may edit
 * (GetCompetitionPermissions - their own, their series', their organization's), drafts included. An admin edits every
 * event, so they get those of the same series or organization besides their own. Never a display's link.
 *
 * Those of the same series first, then of the same organization, then the others, each the newest event first. A series that
 * uses the same display every week is listed once: of its displays with the same name and kind only the newest date's. Two
 * of the same name and kind in one event are two displays and both are listed; the row says their language, as the event's
 * own list does.
 */
readonly final class GetDisplaysOfOtherEvents
{
    public const int NEWEST = 8;
    public const int MORE = 50;

    public function __construct(
        private Connection $database,
        private GetCompetitionPermissions $getCompetitionPermissions,
    ) {
    }

    public function forEvent(string $competitionId, string $playerId, bool $isAdmin): DisplaysOfOtherEvents
    {
        $ids = array_values(array_diff($this->getCompetitionPermissions->forPlayer($playerId)->editableCompetitionIds(), [strtolower($competitionId)]));

        // Who runs one event only pays no statement
        if ($ids === [] && $isAdmin === false) {
            return new DisplaysOfOtherEvents([], []);
        }

        $day = 'COALESCE(c.date_from::date, c.created_at::date)';
        // 2 = the same series, 1 = the same organization
        $closeness = 'CASE WHEN c.series_id = t.series_id THEN 2 WHEN COALESCE(c.organization_id, cs.organization_id) = t.organization_id THEN 1 ELSE 0 END';

        /** @var list<array{id: string, name: string, kind: string, locale: string, uses_live_results: bool, event_name: string, series_name: null|string, date_from: null|string, is_draft: bool}> $rows */
        $rows = $this->database->executeQuery(
            <<<SQL
SELECT id, name, kind, locale, uses_live_results, event_name, series_name, date_from, is_draft
FROM (
    SELECT
        d.id, d.name, d.kind, d.locale, d.uses_live_results, d.created_at,
        c.id AS competition_id, c.name AS event_name, cs.name AS series_name, c.date_from,
        c.is_draft OR COALESCE(cs.is_draft, false) AS is_draft,
        {$day} AS day,
        {$closeness} AS closeness,
        RANK() OVER (PARTITION BY COALESCE(c.series_id, c.id), LOWER(d.name), d.kind ORDER BY {$day} DESC NULLS LAST, c.id DESC) AS newest
    FROM competition_display d
    INNER JOIN competition c ON c.id = d.competition_id
    LEFT JOIN competition_series cs ON cs.id = c.series_id
    CROSS JOIN (
        SELECT target.series_id, COALESCE(target.organization_id, target_series.organization_id) AS organization_id
        FROM competition target
        LEFT JOIN competition_series target_series ON target_series.id = target.series_id
        WHERE target.id = :competitionId
    ) t
    WHERE c.id <> :competitionId
        AND (c.id IN (:ids) OR (:isAdmin AND {$closeness} > 0))
) displays
WHERE newest = 1
ORDER BY closeness DESC, day DESC NULLS LAST, competition_id DESC, created_at, id
LIMIT :limit
SQL,
            ['competitionId' => $competitionId, 'ids' => $ids, 'isAdmin' => $isAdmin, 'limit' => self::NEWEST + self::MORE],
            ['ids' => ArrayParameterType::STRING, 'isAdmin' => 'boolean'],
        )->fetchAllAssociative();

        $displays = array_map(static fn (array $row): DisplayOfAnotherEvent => new DisplayOfAnotherEvent(
            displayId: $row['id'],
            name: $row['name'],
            kind: DisplayKind::from($row['kind']),
            locale: $row['locale'],
            usesLiveResults: $row['uses_live_results'],
            eventName: $row['event_name'],
            seriesName: $row['series_name'],
            dateFrom: $row['date_from'] !== null ? new DateTimeImmutable($row['date_from']) : null,
            isDraft: $row['is_draft'],
            copyId: Uuid::uuid7()->toString(),
        ), $rows);

        return new DisplaysOfOtherEvents(array_slice($displays, 0, self::NEWEST), array_slice($displays, self::NEWEST));
    }
}
