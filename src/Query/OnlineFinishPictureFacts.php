<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Value\OnlineEventType;
use SpeedPuzzling\Web\Value\OnlineFinishPictures;
use SpeedPuzzling\Web\Value\OnlineMediaKind;

/**
 * The pictures around a Finished tap (OnlineFinishPictures) as two columns of any statement that reads
 * `online_entry_event` - nothing for the other events, one index look-up each for a tap. Only pictures the server found
 * in its store (`verified_bytes`).
 */
final readonly class OnlineFinishPictureFacts
{
    /**
     * @param string $event the alias of the `online_entry_event` row
     */
    public static function columns(string $event): string
    {
        $tap = "{$event}.type = '" . OnlineEventType::FinishButton->value . "'";
        $own = "'" . OnlineMediaKind::Button->value . "', '" . OnlineMediaKind::Burst->value . "'";
        $periodic = OnlineMediaKind::Periodic->value;

        return <<<SQL
CASE WHEN {$tap} THEN EXISTS (
        SELECT 1
        FROM online_entry_media picture
        WHERE picture.online_entry_id = {$event}.online_entry_id
            AND picture.kind IN ({$own})
            AND picture.related_event_id = {$event}.id
            AND picture.advance_run_id IS NULL
            AND picture.verified_bytes IS NOT NULL
    ) END AS own_picture,
    CASE WHEN {$tap} THEN (
        SELECT MAX(picture.taken_ms)
        FROM online_entry_media picture
        WHERE picture.online_entry_id = {$event}.online_entry_id
            AND picture.kind = '{$periodic}'
            AND picture.taken_ms <= {$event}.client_ms
            AND picture.advance_run_id IS NULL
            AND picture.verified_bytes IS NOT NULL
    ) END AS last_periodic_ms
SQL;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function of(array $row): null|OnlineFinishPictures
    {
        $own = $row['own_picture'] ?? null;

        if (!is_bool($own)) {
            return null;
        }

        return new OnlineFinishPictures($own, is_numeric($row['last_periodic_ms'] ?? null) ? (int) $row['last_periodic_ms'] : null);
    }
}
