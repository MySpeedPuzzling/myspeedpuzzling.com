<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * An admin marks a store subscription as a test purchase (or takes the mark away) - the admin page shows it with the
 * test purchases; nothing else changes.
 */
readonly final class MarkStoreSubscriptionAsTest
{
    public function __construct(
        public string $storeSubscriptionId,
        public bool $isTest,
    ) {
    }
}
