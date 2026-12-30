<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What a chat remembers of the offer it is about (Entity\Conversation).
 */
readonly final class ChatOffer
{
    public function __construct(
        // Null once it was sold or taken off the list
        public null|string $offerId,
        // Of a whole box its first one
        public null|string $puzzleId,
        // Null = an offer of one puzzle
        public null|string $boxName,
        // The one who reads is its seller
        public bool $isReaders = false,
    ) {
    }
}
