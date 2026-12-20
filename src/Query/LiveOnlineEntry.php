<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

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
}
