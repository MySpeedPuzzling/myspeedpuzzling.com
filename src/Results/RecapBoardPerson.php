<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CountryCode;

/**
 * One line of "You and the people you follow" on the result page (RecapBoard)
 */
readonly final class RecapBoardPerson
{
    public function __construct(
        public string $playerId,
        public null|string $name,
        public string $code,
        public null|string $avatar,
        public null|CountryCode $country,
        public int $seconds,
        public bool $isPlayer,
    ) {
    }
}
