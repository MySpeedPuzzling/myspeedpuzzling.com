<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class ProfilePeople
{
    public function __construct(
        public int $pairs,
        public int $teams,
        public int $followed,
    ) {
    }
}
