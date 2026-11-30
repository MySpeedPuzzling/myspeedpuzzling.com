<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The pace of an unfinished result: pieces placed within the round's time limit (docs/features/competitions-management/
 * unfinished-results-plan.md, "PPM from the time limit") - a real measured pace, the same maths as a finished time's PPM
 * (SolvingTime::calculatePpm(), per person for a pair/team). No limit known (an old result whose round lost its limit)
 * = no PPM.
 */
final readonly class UnfinishedPace
{
    public static function ppm(int $piecesPlaced, null|int $timeLimitSeconds, int $puzzlersCount = 1): null|float
    {
        if ($timeLimitSeconds === null || $timeLimitSeconds < 1 || $piecesPlaced < 1) {
            return null;
        }

        return (new SolvingTime($timeLimitSeconds))->calculatePpm($piecesPlaced, $puzzlersCount);
    }
}
