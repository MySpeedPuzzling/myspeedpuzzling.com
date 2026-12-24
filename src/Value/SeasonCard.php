<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The season's present on Home and the own profile, no notice: it stands under one, or alone. Never two of them, the month goes first.
 */
enum SeasonCard
{
    case Month;
    case Puzzled;
}
