<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * Another delivery of the same store notification is being processed right now - answered with a retryable status.
 */
final class StoreNotificationInFlight extends StoreBillingRetryLater
{
}
