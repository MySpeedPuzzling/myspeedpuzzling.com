<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What one change of RecordRoundResults sets on a round entry. Wire values of `from` / `to`:
 * - result: RoundEntryResult's wire format (null, {"seconds": n}, {"piecesPlaced": n}, {"didNotStart": true})
 * - table_number: null or 1..9999
 * - qualified: true / false
 * - puzzles: RoundEntryPuzzles' wire format (null or a list) - `pick` rounds only (competition toolkit A3)
 * - proposal: a judge rejects a competitor's time proposal (competition toolkit P1) - `from` {"id": "<proposalId>"},
 *   `to` {"status": "rejected", "reason": "not_finished" | "wrong_entry" | "other"}; nothing of the entry changes
 * - missing_pieces: null or 1..9999 - a finished result with pieces missing (competition toolkit T6, a piece missing
 *   from the factory); only on an entry that is finished as the set leaves it, a `result` change to anything else
 *   drops it. Its own field, so a device that does not know it never touches it (official-results.md)
 * - line_up: who played a pair's/team's result - null (everyone), "one_missing" or "substitute" (RoundEntryLineUp,
 *   official-results.md "Who played"); only on a pair/team entry with a result somebody played as the set leaves it,
 *   a `result` change to none or did not start drops it. Its own field for the same reason as missing_pieces
 * - extra_time: true / false - the result was finished in the extra time after the limit, or not finished after keeping
 *   going past it (docs/features/online-competitions/extra-time.md); only next to a finished or unfinished result as
 *   the set leaves it, a `result` change to none or did not start drops it. Its own field for the same reason
 */
enum RoundResultField: string
{
    case Result = 'result';
    case TableNumber = 'table_number';
    case Qualified = 'qualified';
    case Puzzles = 'puzzles';
    case Proposal = 'proposal';
    case MissingPieces = 'missing_pieces';
    case LineUp = 'line_up';
    case ExtraTime = 'extra_time';
}
