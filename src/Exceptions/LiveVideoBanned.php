<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use RuntimeException;

/**
 * A host kept this participant out of the event's live video (LiveVideoBan) - no key (LiveVideoKeys)
 */
final class LiveVideoBanned extends RuntimeException
{
}
