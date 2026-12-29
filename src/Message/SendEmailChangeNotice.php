<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SensitiveParameter;

/**
 * Tells the address an account had that it was replaced
 */
final readonly class SendEmailChangeNotice
{
    public function __construct(
        public string $userId,
        // To this address
        public string $previousEmail,
        public string $newEmail,
        public DateTimeImmutable $changedAt,
        // Null: put back by "Put my address back" - no link that would start it all over
        #[SensitiveParameter]
        public null|string $undoToken,
    ) {
    }
}
