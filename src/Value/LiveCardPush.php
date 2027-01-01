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
        // Said aloud: Apple starts no card without these two (contract "A push that starts an iPhone card")
        public null|string $alertTitle = null,
        public null|string $alertBody = null,
        public bool $hasSound = false,
        // False = it may wait for the phone: a count that changed (Apple's priority 5 takes nothing of the app's budget)
        public bool $isUrgent = true,
    ) {
        if ($event === LiveCardEvent::Start && ($alertTitle === null || $alertBody === null)) {
            throw new \InvalidArgumentException('Apple starts no card without an alert');
        }
    }
}
