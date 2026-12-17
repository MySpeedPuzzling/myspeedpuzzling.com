<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

readonly final class MarkNotificationsAsRead
{
    public function __construct(
        public string $playerId,
        /** The page's "About you": the finishes it does not list stay unread */
        public bool $onlyAboutYou = false,
    ) {
    }
}
