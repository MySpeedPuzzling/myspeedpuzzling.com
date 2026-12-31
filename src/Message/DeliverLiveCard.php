<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;
use SpeedPuzzling\Web\Value\PushPlatform;

/**
 * One change of a stopwatch's card to one phone: one request to APNs or FCM, outside a transaction. It carries no card: what
 * the lock screen may say is worked out when it is sent, and an older revision than the stopwatch has now is not sent any more.
 */
readonly final class DeliverLiveCard implements HandledOutsideTransaction
{
    public function __construct(
        public PushPlatform $platform,
        // LiveCardToken on an iPhone, PushDevice on Android
        public string $targetId,
        public string $stopwatchId,
        public int $revision,
        public bool $isOver,
        public DateTimeImmutable $createdAt,
    ) {
    }
}
