<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Somebody a player registered without their account, at the address the account has too - offered to connect
 */
readonly final class OwnGuestRegistration
{
    public function __construct(
        public string $name,
        public string $claimToken,
    ) {
    }
}
