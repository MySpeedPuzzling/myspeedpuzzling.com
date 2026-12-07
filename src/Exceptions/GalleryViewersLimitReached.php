<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * A gallery is shared with at most GalleryViewer::MAX_PER_GALLERY people (the CollectionViewer cap).
 */
final class GalleryViewersLimitReached extends \Exception
{
}
