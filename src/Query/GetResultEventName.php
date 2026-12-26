<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\GeneratedRoundName;

/**
 * The event a result comes from and its round, by name, for a picture that leaves the site (docs/features/
 * result-picture.md): only while everybody may see the event - a draft or an event waiting for approval is not named.
 */
readonly final class GetResultEventName
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return array{event: null|string, round: null|string, roundGeneratedName: null|GeneratedRoundName}
     */
    public function byTimeId(string $timeId): array
    {
        $public = IsCompetitionPubliclyVisible::SQL_CONDITION;

        /** @var false|array{event_name: null|string, round_name: null|string, round_generated_name: null|string, series_name: null|string, picked_series: null|string} $row */
        $row = $this->database->fetchAssociative(<<<SQL
SELECT
    CASE WHEN {$public} THEN c.name END AS event_name,
    CASE WHEN {$public} THEN cs.name END AS series_name,
    CASE WHEN {$public} THEN round.name END AS round_name,
    CASE WHEN {$public} THEN round.generated_name END AS round_generated_name,
    -- A series picked without its edition
    CASE WHEN c.id IS NULL AND picked.approved_at IS NOT NULL AND picked.rejected_at IS NULL AND picked.is_draft = false THEN picked.name END AS picked_series
FROM puzzle_solving_time pst
    LEFT JOIN competition_round round ON round.id = pst.competition_round_id
    LEFT JOIN competition c ON c.id = COALESCE(round.competition_id, pst.competition_id)
    LEFT JOIN competition_series cs ON cs.id = c.series_id
    LEFT JOIN competition_series picked ON picked.id = pst.competition_series_id
WHERE pst.id = :timeId
SQL, ['timeId' => $timeId]);

        if ($row === false) {
            return ['event' => null, 'round' => null, 'roundGeneratedName' => null];
        }

        $event = $row['event_name'] ?? $row['picked_series'];

        // "Jam No. 154" says little without its series
        if ($row['event_name'] !== null && $row['series_name'] !== null && mb_stripos($row['event_name'], $row['series_name']) === false) {
            $event = $row['series_name'] . ' – ' . $row['event_name'];
        }

        return ['event' => $event, 'round' => $row['round_name'], 'roundGeneratedName' => GeneratedRoundName::fromJson($row['round_generated_name'])];
    }
}
