<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a pair/team time estimate rests on (docs/features/pair-team-predictions/README.md, "Contract between the forward
 * path and the UI"):
 * - `together`: the line-up's own results together (N of them);
 * - `members`: a line-up that never solved together (or a new one from "Choose people…") - from the members' own speeds;
 * - `own_time`: the line-up solved this very puzzle before - its earlier time together.
 */
enum LineUpEstimateBasis: string
{
    case Together = 'together';
    case Members = 'members';
    case OwnTime = 'own_time';
}
