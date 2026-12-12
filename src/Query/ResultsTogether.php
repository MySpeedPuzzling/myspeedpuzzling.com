<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

/**
 * "N together" of a pair/team - ONE number wherever the exact line-up is shown (docs/features/pair-team-predictions/
 * README.md "One 'together' count"): its results that are completed (CountsAsSolve - an unfinished result is not a
 * solve) and not waiting for verification (`suspicious = false` - the read side never counts a suspicious result).
 *
 * Printed by the estimate card's state line and basis sentence, the estimate sheet, the chooser and "Estimates for"
 * rows (GetViewerLineUps, the profile's stored line-up in GetPlayerProfile), the add form's pair/team picker and the
 * Pairs & teams cards (GetCoPuzzlers), the team page's related teams (GetPuzzlingTeamDetail), Insights "How you do
 * together" (GetLineUpSynergyInputs) and stored with the frozen pair/team prediction on add (GroupShownPredictor).
 *
 * Only what is printed: who is offered, in which order, and "has any result" checks keep counting every result
 * (an unfinished competition round is still puzzling together - decision 4 of the unfinished results plan).
 */
readonly final class ResultsTogether
{
    /**
     * FILTER / WHERE fragment for a row of `$alias` (a puzzle_solving_time alias). Wrapped in parentheses.
     */
    public static function condition(string $alias): string
    {
        return "({$alias}.suspicious = false AND " . CountsAsSolve::condition($alias) . ')';
    }
}
