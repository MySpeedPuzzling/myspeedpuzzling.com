<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;
use SpeedPuzzling\Web\Value\PushMessage;

/**
 * One push to one device: one HTTP/2 request to APNs or FCM, outside a transaction (it waits for the provider). One
 * message per device, so a retry never pushes twice to a device that already got it.
 */
readonly final class DeliverPush implements HandledOutsideTransaction
{
    public function __construct(
        public string $deviceId,
        public PushMessage $message,
        public DateTimeImmutable $createdAt,
    ) {
    }
}
