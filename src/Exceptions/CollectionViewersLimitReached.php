<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

/**
 * A collection is shared with at most CollectionViewer::MAX_PER_COLLECTION people.
 */
final class CollectionViewersLimitReached extends \Exception
{
}
