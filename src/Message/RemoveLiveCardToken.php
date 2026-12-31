<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The card is over, or Apple says the token is dead. Not removed when the app sent another token since.
 */
readonly final class RemoveLiveCardToken
{
    public function __construct(
        public string $liveCardTokenId,
        #[\SensitiveParameter]
        public string $token,
    ) {
    }
}
