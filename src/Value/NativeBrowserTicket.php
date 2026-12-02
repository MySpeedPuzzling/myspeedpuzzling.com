<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A one-time ticket that lets the system browser open one page or file of a signed-in player
 * (NativeBrowserTicketStore, docs/features/mobile-apps/native-chrome.md WP13).
 */
final readonly class NativeBrowserTicket
{
    public function __construct(
        public string $userIdentifier,
        public string $path,
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
