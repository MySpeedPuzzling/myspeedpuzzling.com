<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use RuntimeException;

/**
 * v12's new fit cannot be right (OwnRecordPart::problem()): it is not stored, the last one stays, and the warning of the
 * daily command carries the reason.
 */
final class OwnRecordFitRejected extends RuntimeException
{
}
