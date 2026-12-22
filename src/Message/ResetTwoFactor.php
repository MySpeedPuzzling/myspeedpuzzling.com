<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

final readonly class ResetTwoFactor
{
    public function __construct(
        public string $userId,
    ) {
    }
}
