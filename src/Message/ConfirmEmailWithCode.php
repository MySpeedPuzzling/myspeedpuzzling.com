<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SensitiveParameter;

/**
 * Answers true when the code was right (ConfirmEmailWithCodeHandler)
 */
readonly final class ConfirmEmailWithCode
{
    public function __construct(
        public string $userId,
        #[SensitiveParameter]
        public string $code,
    ) {
    }
}
