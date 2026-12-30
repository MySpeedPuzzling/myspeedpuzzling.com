<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The first e-mail to a new account came back: another address, without the password
 */
readonly final class CorrectUndeliverableEmail
{
    public function __construct(
        public string $userId,
        public string $newEmail,
    ) {
    }
}
