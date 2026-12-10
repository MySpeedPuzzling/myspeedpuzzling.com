<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The personal link of somebody who joined through the join link and gave an e-mail address (docs/features/
 * online-competitions/join-link.md D7) - queued after the commit (async), never carrying the token itself: the handler
 * reads it fresh.
 */
readonly final class SendOnlineJoinLinkEmail
{
    public function __construct(
        public string $participantId,
        public string $roundId,
        public string $locale,
    ) {
    }
}
