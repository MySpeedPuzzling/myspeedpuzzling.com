<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

readonly final class OnlinePairingCodeIssued
{
    public function __construct(
        public string $code,
        public DateTimeImmutable $expiresAt,
    ) {
    }
}
