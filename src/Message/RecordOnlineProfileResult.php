<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\OnlineProfileResultStatus;

/**
 * What became of an online result on its way to the profile (OnlineProfileResult) - written by
 * AddOnlineResultToProfileHandler after the add, edit or delete it dispatched, in a transaction of its own, under the
 * entry's lock (two members of a team finishing at once write one after the other).
 */
readonly final class RecordOnlineProfileResult implements SerializedByLock
{
    public function __construct(
        public string $roundId,
        public string $entryRef,
        public string $playerId,
        public string $timeId,
        public OnlineProfileResultStatus $status,
        public null|string $reason = null,
        public null|int $seconds = null,
        public null|int $piecesPlaced = null,
        public bool $firstTry = false,
        public null|string $photoPath = null,
        public null|DateTimeImmutable $revealsAt = null,
        public null|string $fingerprint = null,
        public null|bool $photosPublic = null,
    ) {
    }

    public function lockKey(): string
    {
        return 'online-profile-result:' . strtolower($this->roundId) . ':' . $this->entryRef;
    }
}
