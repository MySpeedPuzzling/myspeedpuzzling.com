<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * Somebody who asked the owner to lend them one puzzle and has not got it yet (GetBorrowRequests::openAsksOfPuzzle()).
 */
final readonly class BorrowAskOfPuzzle
{
    public function __construct(
        public string $requestId,
        private null|string $askerName,
        private string $askerCode,
    ) {
    }

    public function askerDisplayName(): string
    {
        return PlayerDisplayName::of($this->askerName, $this->askerCode);
    }
}
