<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class DueEventReminder
{
    public function __construct(
        public string $playerId,
        public string $participantId,
        public null|string $roundId,
    ) {
    }
}
