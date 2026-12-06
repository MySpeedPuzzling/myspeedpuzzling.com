<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A listing shows at most ListingPhotoLimits::MAX_PER_LISTING photos (docs/features/collections/home-collection/
 * README.md "On a listing") - nothing is changed when more are ticked.
 */
final class ListingPhotosLimitReached extends UnprocessableEntityHttpException
{
}
