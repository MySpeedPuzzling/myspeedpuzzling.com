<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Api\V1;

final class LeagueAwardEntryResponse
{
    public function __construct(
        public string $name,
        public int $value,
        public null|string $valueText,
    ) {
    }
}
