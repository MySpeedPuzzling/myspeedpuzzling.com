<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * When "count the best N" drops scores (leagues J14) - only meaningful with `count_best` set.
 */
enum StandingDropTiming: string
{
    // Until every round of the standing is counted all scores add up (a team that missed one is listed after, "3 of 4");
    // once all are counted, the best N (default)
    case AtEnd = 'at_end';
    // Every week: of M rounds after k counted, the best max(1, k − (M − N)) - the rounds that may be dropped are spent
    // first, a team that missed a week stays ranked
    case EveryWeek = 'every_week';
}
