<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Turned on or off: the owner gets an e-mail
 */
final readonly class TwoFactorChanged
{
    public function __construct(
        public string $userId,
        public bool $enabled,
    ) {
    }
}
