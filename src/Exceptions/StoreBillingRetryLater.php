<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * Store billing could not finish now and the caller should try again: a webhook answers 503 so the store redelivers
 * (Apple 1/12/24/48/72 h, Pub/Sub backoff), an attach request tells the app the purchase shows up within minutes.
 */
abstract class StoreBillingRetryLater extends \RuntimeException
{
}
