<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PlayerNotice;
use SpeedPuzzling\Web\Value\SeasonCard;

/**
 * What stands above the content of Home and of the own profile: at most one notice, and in its season one card under it
 */
readonly final class AboveTheContent
{
    public function __construct(
        public null|PlayerNotice $notice = null,
        public null|SeasonCard $seasonCard = null,
    ) {
    }
}
