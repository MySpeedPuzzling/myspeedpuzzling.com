<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\LockScreenSettings;

readonly final class GetLockScreenSettings
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function ofPlayer(string $playerId): LockScreenSettings
    {
        $stored = $this->database
            ->executeQuery('SELECT lock_screen FROM push_settings WHERE player_id = :playerId', ['playerId' => $playerId])
            ->fetchOne();

        if (is_string($stored) === false) {
            return new LockScreenSettings();
        }

        /** @var array<string, bool> $chosen */
        $chosen = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);

        return new LockScreenSettings($chosen);
    }
}
