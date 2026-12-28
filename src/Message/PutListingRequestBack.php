<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\ListingRequestLock;

/**
 * Undo after the buyer withdrew a request, or a part of it, that had no answer yet (docs/features/undo.md).
 */
readonly final class PutListingRequestBack implements SerializedByLock
{
    /**
     * @param list<string> $itemIds what was withdrawn
     */
    public function __construct(
        public string $requestId,
        public string $buyerId,
        public array $itemIds,
    ) {
    }

    public function lockKey(): string
    {
        return ListingRequestLock::requestKey($this->requestId);
    }
}
