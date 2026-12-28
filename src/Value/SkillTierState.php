<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What the place of the skill tier under the profile's tabs says (SkillTierStanding)
 */
enum SkillTierState
{
    case Tier;
    case NotYet;
    /** For members */
    case Locked;
}
