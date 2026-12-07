<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * The number of copies of a collection item is 1 to CollectionItem::MAX_COPIES - anything else is refused before
 * anything is changed.
 */
final class InvalidCopies extends UnprocessableEntityHttpException
{
}
