<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use SpeedPuzzling\Web\Value\OnlineEventType;

/**
 * An `online_entry` somebody took part in the live round with (or opened it with): not one that exists only because of a
 * solve recorded in advance (docs/features/online-competitions/venue-parts.md §7) - its mere existence would tell a
 * reader that the person has a recording. For every reader that looks at whether there is an entry; readers of its media
 * filter by `advance_run_id IS NULL`, the run's events stand in their own table.
 */
final readonly class LiveOnlineEntry
{
    /**
     * @param string $entry the alias of the `online_entry` row
     */
    public static function condition(string $entry): string
    {
        return <<<SQL
(
    {$entry}.ready_at IS NOT NULL
    OR NOT EXISTS (SELECT 1 FROM online_advance_run advance_run WHERE advance_run.online_entry_id = {$entry}.id)
    OR EXISTS (SELECT 1 FROM online_entry_event live_event WHERE live_event.online_entry_id = {$entry}.id)
)
SQL;
    }

    /**
     * Whoever was in the round while it ran: ready, the start on their screen, or something of the end reported - since its
     * clock started. Narrower than condition(): a link opened days before, its welcome read, is no taking part. A Reset
     * begins anew, a round that never ran has nobody.
     *
     * @param string $entry the alias of the `online_entry` row
     * @param string $round the alias of its `competition_round` row
     */
    public static function tookPartCondition(string $entry, string $round): string
    {
        $types = implode(', ', array_map(static fn (OnlineEventType $type): string => "'{$type->value}'", [
            OnlineEventType::DeviceReady,
            OnlineEventType::StartSeen,
            OnlineEventType::FinishButton,
            OnlineEventType::TimeUpPieces,
            OnlineEventType::TimeUpStopped,
        ]));

        return <<<SQL
EXISTS (
    SELECT 1
    FROM online_entry_event part_event
    WHERE part_event.online_entry_id = {$entry}.id
        AND part_event.type IN ({$types})
        AND part_event.received_at_ms >= EXTRACT(EPOCH FROM {$round}.stopwatch_started_at AT TIME ZONE 'UTC') * 1000
)
SQL;
    }
}
