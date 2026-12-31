<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

readonly final class EditPushSettings
{
    /**
     * @param array<string, bool> $categories PushCategory value => on; a kind missing here stays as it is
     */
    public function __construct(
        public string $playerId,
        public array $categories,
    ) {
    }
}
