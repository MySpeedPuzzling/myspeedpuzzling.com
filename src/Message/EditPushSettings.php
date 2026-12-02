<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

readonly final class EditPushSettings
{
    /**
     * @param array<string, bool> $categories PushCategory value => on
     */
    public function __construct(
        public string $playerId,
        public array $categories,
    ) {
    }
}
