<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where a result was saved from (puzzle_solving_time.created_via), so the duplicate-results numbers can tell which
 * path still saves twice (docs/features/duplicate-results.md). Results saved before it existed have none.
 */
enum SolvingTimeSource: string
{
    case Form = 'form';
    case Stopwatch = 'stopwatch';
    case Api = 'api';
    // An organizer's results sheet (docs/features/event-results-import/README.md) - the result is the event's
    case EventImport = 'event_import';
    // A player's own spreadsheet (docs/features/data-import/writer.md) - the result is the player's, written by
    // ImportedResultWriter beside the add form's handlers
    case SpreadsheetImport = 'spreadsheet_import';
    // "Mark as solved" on several puzzles at once - a backlog solved before joining (docs/features/collections/bulk-actions.md
    // "Mark as solved"): relax results without a time, never told to followers, logged at the moment of marking - so
    // `tracked_at` is no solve moment (no hour, like an import)
    case Bulk = 'bulk';
    // An online round's confirmed result that went to the player's profile by itself (docs/features/online-competitions/
    // venue-parts.md §1 "The result goes to the profile", AddOnlineResultToProfile) - otherwise an ordinary add: feed,
    // followers' bell, XP and achievements as always
    case OnlineRound = 'online_round';
    // Official times the player ticked on "Your official times" and saved together (docs/features/competitions-management/
    // official-results.md "Several at once"). The day is the round's and the result is news like any other, but it is
    // logged long after the solve and ten at a time - so `tracked_at` is no solve moment (no hour), and followers get no bell.
    // One added through the form is `form`
    case OfficialEntry = 'official_entry';
}
