<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use RuntimeException;

/**
 * v13's new fit cannot be right (UsualChangeModel::problem()): it is not stored, the last one stays, and the warning of the
 * daily command carries the reason.
 */
final class UsualChangeFitRejected extends RuntimeException
{
}
