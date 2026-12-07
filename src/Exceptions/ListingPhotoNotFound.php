<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A photo shown on a sell/swap listing that does not exist - or is on somebody else's listing.
 */
final class ListingPhotoNotFound extends NotFoundHttpException
{
}
