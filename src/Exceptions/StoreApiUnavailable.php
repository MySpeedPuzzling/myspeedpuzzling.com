<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * The store's API (or Stripe, asked whether a subscription still runs) did not answer usably - timeout, 5xx, 429,
 * missing credentials. Never a reason to write membership: the sync fails closed and is retried.
 */
final class StoreApiUnavailable extends StoreBillingRetryLater
{
}
