<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SensitiveParameter;

readonly final class ChangeAccountEmail
{
    public function __construct(
        public string $userId,
        public string $newEmail,
        // Null: the account signs in with Google, Apple… only and has no password to ask for
        #[SensitiveParameter]
        public null|string $currentPassword,
    ) {
    }
}
