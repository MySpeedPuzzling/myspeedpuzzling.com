<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\GeneratedRoundName;

readonly final class CompetitionRoundInfo
{
    public function __construct(
        public string $id,
        public string $name,
        public string $textColor,
        public string $color,
        // What the name says when we made it ourselves (RoundNames)
        public null|GeneratedRoundName $generatedName = null,
    ) {
    }
}
