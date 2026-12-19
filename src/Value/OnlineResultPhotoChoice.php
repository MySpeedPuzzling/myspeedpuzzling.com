<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * The finish photo of an online result on its way to the profile (docs/features/online-competitions/venue-parts.md §1
 * "The photo", OnlineEntry::$resultPhotoChoice): `auto` = the sharpest still after Done (OnlineResultPhotoPick), `none` =
 * the player took it off ("Remove"), `chosen` = another still the player picked ("Choose another", built later).
 */
enum OnlineResultPhotoChoice: string
{
    case Auto = 'auto';
    case None = 'none';
    case Chosen = 'chosen';
}
