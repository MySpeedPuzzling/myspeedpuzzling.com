<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PasswordResetToken;

final readonly class EmailChangeUndone
{
    public function __construct(
        public string $email,
        // For choosing a new password; null = the account signs in with Google, Apple… only and stays so
        public null|PasswordResetToken $passwordResetToken,
    ) {
    }
}
