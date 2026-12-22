<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

final readonly class EnableTwoFactor
{
    public function __construct(
        public string $userId,
        #[\SensitiveParameter]
        public string $secret,
        #[\SensitiveParameter]
        public string $code,
        // Checked when the account has one
        #[\SensitiveParameter]
        public string $currentPassword,
    ) {
    }
}
