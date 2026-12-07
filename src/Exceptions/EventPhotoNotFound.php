<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * An event photo this viewer may not see, or that is gone.
 */
final class EventPhotoNotFound extends NotFoundHttpException
{
}
