<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\LoungeLock;

/**
 * A line in the lounge's chat (venue-parts.md §4 "Chat"): by the person of a personal link (`participantId`, `roundId`
 * = the link's round) or by a host (`hostPlayerId`). `messageId` is the page's (a repeat changes nothing). Text only,
 * at most 500 characters. Under the lounge's lock: its `scopeSeq` follows the commits and the pace (2 s, slow 30 s) holds
 * for two devices at once.
 */
readonly final class SendLoungeMessage implements SerializedByLock
{
    public function __construct(
        public string $messageId,
        public string $competitionId,
        public string $scope,
        public string $roundId,
        public null|string $participantId,
        public null|string $hostPlayerId,
        public string $text,
        // A table's chat (F3): only who sits there or a host visiting it - the line's scope is `table:{id}`
        public null|string $tableId = null,
    ) {
    }

    public function lockKey(): string
    {
        return LoungeLock::key($this->scope);
    }
}
