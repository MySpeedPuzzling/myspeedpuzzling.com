<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * Who a message is written to, as the viewer may see them: somebody hidden from them is "Hidden Puzzler #CODE" without a
 * picture and a flag (Services\MessageRecipients).
 */
readonly final class MessageRecipient
{
    public function __construct(
        public string $playerId,
        public string $name,
        public null|string $avatar,
        public null|string $country,
        public bool $isHidden,
    ) {
    }
}
