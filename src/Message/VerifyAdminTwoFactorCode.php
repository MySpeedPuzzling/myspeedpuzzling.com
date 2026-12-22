<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

final readonly class VerifyAdminTwoFactorCode
{
    public function __construct(
        public string $userId,
        #[\SensitiveParameter]
        public string $code,
    ) {
    }
}
