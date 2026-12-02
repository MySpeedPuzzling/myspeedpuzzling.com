<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * The store answered for good that it does not know this purchase (Google 400 / 404 / 410 - a token it never issued or
 * one expired more than 60 days ago; Apple "transaction not found" in production and in the sandbox). Asking again
 * changes nothing, so it is NOT a StoreBillingRetryLater: a notification about it is answered 2xx and recorded as
 * `ignored_unknown`, never redelivered for days (review S2). Nothing is written from it.
 */
final class StorePurchaseGone extends \RuntimeException
{
}
