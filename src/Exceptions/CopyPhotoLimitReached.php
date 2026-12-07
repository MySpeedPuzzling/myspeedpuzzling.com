<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A collection item holds at most CopyPhotoLimits::MAX_PER_ITEM photos of the player's copy - adding one more is
 * refused (docs/features/collections/home-collection/README.md "Photos of your copy").
 */
final class CopyPhotoLimitReached extends UnprocessableEntityHttpException
{
}
