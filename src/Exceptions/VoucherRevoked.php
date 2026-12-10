<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Exception;

/**
 * The voucher was paid for and the payment was refunded or lost in a dispute
 */
final class VoucherRevoked extends Exception
{
}
