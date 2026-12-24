<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use RuntimeException;

/**
 * The commentator seat was removed, or "Broadcast" turned off, while its key was being made: the participant just made in
 * the hall is deleted again, no key (LiveVideoKeys::commentator())
 */
final class CommentatorSeatClosed extends RuntimeException
{
}
