<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\OnlineTableSeatStatus;

/**
 * What JoinOnlineTable did: the person sits or knocks now, and the tables they left on the way (their video rooms - the
 * caller takes them out after the commit)
 */
final readonly class JoinedOnlineTable
{
    /**
     * @param list<string> $left
     */
    public function __construct(
        public OnlineTableSeatStatus $status,
        public array $left,
    ) {
    }
}
