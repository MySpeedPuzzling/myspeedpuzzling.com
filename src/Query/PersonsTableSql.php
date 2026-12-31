<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

/**
 * The name (or number) of somebody's table in a round, where players see it on the site too: the event's competitor pages
 * are on, and the round's table numbers are not switched off. Else the numbers are the organiser's own plan (GetCompetitorPage).
 */
final class PersonsTableSql
{
    /**
     * Aliases of competition, competition_round, competition_participant_round and competition_team
     */
    public static function name(string $competition, string $round, string $entry, string $team): string
    {
        $number = "COALESCE({$entry}.table_number, {$team}.table_number)";
        $label = TableLabelSql::label($round, $number);

        return "CASE WHEN {$competition}.competitor_pages AND {$round}.table_numbers_off = false THEN COALESCE({$label}, CAST({$number} AS VARCHAR)) END";
    }
}
