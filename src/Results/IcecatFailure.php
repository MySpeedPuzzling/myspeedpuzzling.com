<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Why an Open Icecat lookup failed - never cached. `accountRefused` = Icecat does not accept our user name / token,
 * which only a person can fix (a warning), unlike a timeout or an outage (routine, info).
 */
final readonly class IcecatFailure
{
    public function __construct(
        public string $reason,
        public bool $accountRefused = false,
    ) {
    }
}
