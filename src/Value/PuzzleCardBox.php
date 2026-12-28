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
     * Is there anything an estimate could say? Nothing under a time that shares the box with one that waits, or on a puzzle whose
     * picture is still secret: then nobody has to ask for it.
     */
    public static function usesEstimate(PuzzleCardTimes $times): bool
    {
        return $times->hasTime() === false || $times->lines === PuzzleCardLines::TwoWithPredictions;
    }

    /**
     * @param null|PersonalEstimate $estimate null also when none was asked for (usesEstimate(), no membership, switched off)
     */
    public static function decide(PuzzleCardTimes $times, bool $isMember, bool $predictionsOff, bool $pictureIsSecret, null|PersonalEstimate $estimate): self
    {
        $hasTwoLines = $times->lines->areTwo($predictionsOff);
        $likely = self::likelyUnderATime($hasTwoLines, $isMember, $estimate, $times->bestSoloSeconds);
        $shown = in_array($likely, [PuzzleCardBoxSecondLine::Likely, PuzzleCardBoxSecondLine::Community], true) ? $estimate : null;

        if ($times->bestSoloSeconds !== null) {
            return new self(PuzzleCardBoxLead::OwnBest, $likely, $hasTwoLines, $times->bestSoloSeconds, estimate: $shown);
        }

        $together = $times->bestPairSeconds ?? $times->bestTeamSeconds;

        if ($together !== null) {
            $lead = $times->bestPairSeconds !== null ? PuzzleCardBoxLead::PairBest : PuzzleCardBoxLead::TeamBest;

            // Two lines are the most: their own time that waits stands before a prediction
            return $times->waitingSoloSeconds !== null
                ? new self($lead, PuzzleCardBoxSecondLine::Waiting, $hasTwoLines, $together, $times->waitingSoloSeconds)
                : new self($lead, $likely, $hasTwoLines, $together, estimate: $shown);
        }

        $waiting = $times->waitingSoloSeconds ?? $times->waitingGroupSeconds;

        if ($waiting !== null) {
            return new self(PuzzleCardBoxLead::Waiting, $likely, $hasTwoLines, $waiting, estimate: $shown);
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
     * What is likely for them alone, under a time they have: the range every list shows for the puzzle. Beside their own best a
     * slower one never stands as their next try.
     */
    private static function likelyUnderATime(bool $hasTwoLines, bool $isMember, null|PersonalEstimate $estimate, null|int $bestSoloSeconds): null|PuzzleCardBoxSecondLine
    {
        return match (true) {
            $hasTwoLines === false => null,
            $isMember === false => PuzzleCardBoxSecondLine::ForMembers,
            $estimate === null => PuzzleCardBoxSecondLine::TooLittleData,
            $estimate->isCommunity() => PuzzleCardBoxSecondLine::Community,
            $bestSoloSeconds !== null && OwnBestOutlook::of($estimate->seconds(), $estimate->roundedSeconds(), $bestSoloSeconds) === OwnBestOutlook::BarHigh => PuzzleCardBoxSecondLine::BarHigh,
            default => PuzzleCardBoxSecondLine::Likely,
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
