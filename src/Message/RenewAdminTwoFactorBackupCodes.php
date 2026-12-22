<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

final readonly class RenewAdminTwoFactorBackupCodes
{
    public function __construct(
        public string $userId,
    ) {
    }
}
