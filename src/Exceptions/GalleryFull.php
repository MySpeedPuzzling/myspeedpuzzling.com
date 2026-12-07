<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * A gallery holds at most GalleryLimits::MAX_ITEMS results.
 */
final class GalleryFull extends \Exception
{
}
