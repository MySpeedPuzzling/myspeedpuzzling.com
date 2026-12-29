<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;

/**
 * Lines the site itself wrote into chats (SystemMessageSender) are saved: whoever has one of the chats, the list of chats or any
 * other page open sees them now. Sent with DispatchAfterCurrentBusStamp - never before the save it is about, and never holding
 * the rows it locked while the hub answers.
 */
readonly final class ShowSystemMessagesLive implements HandledOutsideTransaction
{
    /**
     * @param non-empty-list<string> $chatMessageIds
     */
    public function __construct(
        public array $chatMessageIds,
    ) {
    }
}
