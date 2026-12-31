<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What one push says about a card. An end carries the card too: Apple shows its last state until the card is gone.
 */
final readonly class LiveCardPush
{
    public function __construct(
        public LiveCardEvent $event,
        public LiveCard $card,
        // Only a start is said aloud, Apple starts no card without these two (contract "A push that starts an iPhone card")
        public null|string $alertTitle = null,
        public null|string $alertBody = null,
    ) {
        if ($event === LiveCardEvent::Start && ($alertTitle === null || $alertBody === null)) {
            throw new \InvalidArgumentException('Apple starts no card without an alert');
        }
    }
}
