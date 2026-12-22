<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

final readonly class EnableAdminTwoFactor
{
    public function __construct(
        public string $userId,
        #[\SensitiveParameter]
        public string $secret,
        #[\SensitiveParameter]
        public string $code,
    ) {
    }
}
