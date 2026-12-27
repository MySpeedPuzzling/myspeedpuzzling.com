<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class PlayerMonthPicture
{
    public function __construct(
        public string $image,
        public null|float $ratio,
    ) {
    }
}
