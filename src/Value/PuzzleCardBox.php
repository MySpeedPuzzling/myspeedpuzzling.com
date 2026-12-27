<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Results\PersonalEstimate;
use SpeedPuzzling\Web\Results\PuzzleCardTimes;

/**
 * The viewer's box on the puzzle's card: what the puzzle is to them (docs/features/puzzle-card.md "Your box"). Decided here
 * for every case, the template only writes it down:
 * - the time that counts leads: the own best, else the best together with somebody, else one that waits for verification;
 * - without a time the likely one, which a member sees - an average of everybody is never called theirs;
 * - a lock only where a member gets something: none while the picture is kept secret, nobody has a prediction then;
 * - under the own best the next try: the range, or that the bar is high - a slower time is never announced for a repeat
 *   (docs/features/insights/prediction-feel.md, decision 13).
 */
readonly final class PuzzleCardBox
{
    private function __construct(
        public PuzzleCardBoxLead $lead,
        public null|PuzzleCardBoxSecondLine $secondLine,
        /** Its height, whatever stands in it: the list said so before the card came (PuzzleCardLines) */
        public bool $hasTwoLines,
        /** The time it leads with */
        public null|int $seconds = null,
        /** The one the second line says waits for verification */
        public null|int $waitingSeconds = null,
        public null|PersonalEstimate $estimate = null,
    ) {
    }

    /**
     * Is there anything an estimate could say? Nothing under a time together with somebody, one that waits, or one from an
     * unboxed solve only: then nobody has to ask for it.
     */
    public static function usesEstimate(PuzzleCardTimes $times): bool
    {
        return $times->bestSoloSeconds !== null
            ? $times->lines === PuzzleCardLines::TwoWithPredictions
            : $times->hasTime() === false;
    }

    /**
     * @param null|PersonalEstimate $estimate null also when none was asked for (usesEstimate(), no membership, switched off)
     */
    public static function decide(PuzzleCardTimes $times, bool $isMember, bool $predictionsOff, bool $pictureIsSecret, null|PersonalEstimate $estimate): self
    {
        $hasTwoLines = $times->lines->areTwo($predictionsOff);

        if ($times->bestSoloSeconds !== null) {
            $nextTry = match (true) {
                $hasTwoLines === false => null,
                $isMember === false => PuzzleCardBoxSecondLine::ForMembers,
                // None that rests on their own solves (a time to predict from always gives one)
                $estimate?->basis !== EstimateBasis::YourSolves => null,
                $estimate->leadsWithOwnBest() => PuzzleCardBoxSecondLine::BarHigh,
                default => PuzzleCardBoxSecondLine::NextTry,
            };

            return new self(PuzzleCardBoxLead::OwnBest, $nextTry, $hasTwoLines, $times->bestSoloSeconds, estimate: $nextTry === PuzzleCardBoxSecondLine::NextTry ? $estimate : null);
        }

        $together = $times->bestPairSeconds ?? $times->bestTeamSeconds;

        if ($together !== null) {
            return new self(
                $times->bestPairSeconds !== null ? PuzzleCardBoxLead::PairBest : PuzzleCardBoxLead::TeamBest,
                $hasTwoLines ? PuzzleCardBoxSecondLine::Waiting : null,
                $hasTwoLines,
                $together,
                $hasTwoLines ? $times->waitingSoloSeconds : null,
            );
        }

        $waiting = $times->waitingSoloSeconds ?? $times->waitingGroupSeconds;

        if ($waiting !== null) {
            return new self(PuzzleCardBoxLead::Waiting, null, $hasTwoLines, $waiting);
        }

        return match (true) {
            $predictionsOff, $pictureIsSecret => new self(PuzzleCardBoxLead::NoEstimate, null, $hasTwoLines),
            $isMember === false => new self(PuzzleCardBoxLead::ForMembers, null, $hasTwoLines),
            $estimate === null => new self(PuzzleCardBoxLead::NoEstimate, null, $hasTwoLines),
            $estimate->isCommunity() => new self(PuzzleCardBoxLead::Community, null, $hasTwoLines, estimate: $estimate),
            default => new self(PuzzleCardBoxLead::Likely, null, $hasTwoLines, estimate: $estimate),
        };
    }

    /**
     * It has no time and only says "Not solved yet" - over "Nobody has a time yet" that is the same thing twice, so there it is
     * left out. The lock as well: only some of these puzzles have a prediction (from their picture), it would promise it for all
     */
    public function saysOnlyNotSolved(PuzzleCardTimes $times): bool
    {
        return in_array($this->lead, [PuzzleCardBoxLead::NoEstimate, PuzzleCardBoxLead::ForMembers], true) && $times->solveCount === 0;
    }
}
