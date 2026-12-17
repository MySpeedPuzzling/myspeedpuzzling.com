<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Value\CollectionOrder;

/**
 * The order the owner gave their collections on the library page (CollectionOrder).
 */
readonly final class ReorderCollections
{
    /**
     * @param list<string> $order collection ids from the top, CollectionOrder::MAIN for the main one
     */
    public function __construct(
        public string $playerId,
        public array $order,
    ) {
    }
}
