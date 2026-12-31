<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;
use SpeedPuzzling\Web\Value\RoundCardNews;

/**
 * News of a round's card to up to PHONES_AT_ONCE phones: requests to APNs and FCM side by side, outside a transaction. It
 * carries no card: what the lock screens may say is worked out when it is sent.
 */
readonly final class DeliverRoundCards implements HandledOutsideTransaction
{
    public const int PHONES_AT_ONCE = 100;

    /**
     * @param list<string> $cardTokenIds LiveCardToken: the round's card on an iPhone, or where a card can be started
     * @param list<string> $deviceIds PushDevice: Android
     */
    public function __construct(
        public string $roundId,
        public RoundCardNews $news,
        public int $revision,
        public array $cardTokenIds,
        public array $deviceIds,
        public DateTimeImmutable $createdAt,
        // Tried this many times before: a busy provider gets only the phones that failed again
        public int $attempt = 0,
    ) {
    }
}
