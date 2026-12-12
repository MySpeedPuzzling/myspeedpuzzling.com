<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a pair/team's synergy says about solving together (Insights "How you do together", LineUpSynergies) - neutral
 * words in the page, never blame.
 */
enum SynergyVerdict: string
{
    /** Together at least 3 % faster than your solo paces predict (LineUpSynergies::AS_EXPECTED) */
    case GreatMatch = 'great_match';
    case AsExpected = 'as_expected';
    /** Together at least 3 % slower than your solo paces predict */
    case FasterApart = 'faster_apart';
    /** Fewer than 5 results the model compared (LineUpSynergies::MIN_RESULTS) */
    case NotSureYet = 'not_sure_yet';
    /** A guest (or a member without a pace) is in it: no solo pace to compare with - listed without a number */
    case NoSoloPace = 'no_solo_pace';
}
