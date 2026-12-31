<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

readonly final class EditLockScreenSettings
{
    /**
     * @param array<string, bool> $switches LockScreenSwitch value => on; one missing here stays as it is
     */
    public function __construct(
        public string $playerId,
        public array $switches,
    ) {
    }
}
