<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\HomeNotice;
use SpeedPuzzling\Web\Value\HomeSeasonCard;

/**
 * What stands above Home's feed: at most one notice, and in its season one card under it
 */
readonly final class AboveHomeFeed
{
    public function __construct(
        public null|HomeNotice $notice = null,
        public null|HomeSeasonCard $seasonCard = null,
    ) {
    }
}
