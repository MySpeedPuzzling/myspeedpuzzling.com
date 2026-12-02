<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * App Store Server API error 4040010 - the transaction is not in this environment (ask the other one, row A17).
 */
final class AppStoreTransactionNotFound extends \RuntimeException
{
}
