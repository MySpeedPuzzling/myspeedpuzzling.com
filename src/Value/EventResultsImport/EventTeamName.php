<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\EventResultsImport;

/**
 * The name a pair/team result carries at its event (docs/features/event-results-import/README.md "Display"): for a
 * result imported from the organizer's sheet it is the sheet's name, kept for good - a claim may move the result into
 * the people's own pair/team (PuzzlingTeamMemberConversion merges on the same people), and that team's own name, or
 * none, must never replace the name the team had at the event. Every other result: its pair's/team's name.
 */
final class EventTeamName
{
    /**
     * SQL: the name of the pair/team result `$alias` (a puzzle_solving_time row) - NULL for a solo result and for an
     * unnamed pair/team. The sheet's name is looked up only for an imported result, never once per tracked time.
     */
    public static function sql(string $alias): string
    {
        return <<<SQL
CASE WHEN {$alias}.puzzling_team_id IS NOT NULL THEN COALESCE(
    CASE WHEN {$alias}.created_via = 'event_import' THEN (SELECT eir.name FROM event_imported_result eir WHERE eir.solving_time_id = {$alias}.id) END,
    (SELECT puzzling_team.name FROM puzzling_team WHERE puzzling_team.id = {$alias}.puzzling_team_id)
) END
SQL;
    }
}
