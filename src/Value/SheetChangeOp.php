<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What one change of a participants sheet change set does (SheetChange) - the `op` of the wire format,
 * docs/features/competitions-management/participants-spreadsheet.md §6.
 */
enum SheetChangeOp: string
{
    case NewParticipant = 'newParticipant';
    case Field = 'field';
    case Player = 'player';
    case Place = 'place';
    case NewTeam = 'newTeam';
    case RenameTeam = 'renameTeam';
    case DeleteTeam = 'deleteTeam';
    case Remove = 'remove';
    case Restore = 'restore';
    case TeamSize = 'teamSize';
    // The organiser's "no" to a player's pending link request (participant-linking.md §5.3) - never undone
    case DeclineLinkRequest = 'declineLinkRequest';
    // The division of an entry of a round that uses divisions (shared-puzzles-and-divisions.md §3.3): a solo entry's
    // own (by participant), a pair's/team's (by team); `from` / `to` = the division id, '' = none
    case Division = 'division';
    // Somebody's answer to one of the organiser's own registration questions (registration.md "Own questions"); `from` / `to` =
    // SheetAnswerValue
    case Answer = 'answer';
    // The organisers' yes or no to somebody asked for on a free place of a pair or team (CompetitionTeamWish); `to` = added / declined. The
    // yes comes in one group with the changes that put the person in, the no is never undone
    case TeamWish = 'teamWish';
}
