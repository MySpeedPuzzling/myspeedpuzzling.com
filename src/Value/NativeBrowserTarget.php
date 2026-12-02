<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

final readonly class NativeBrowserTarget
{
    public function __construct(
        public string $pathAndQuery,
        public bool $needsSession,
    ) {
    }
}
