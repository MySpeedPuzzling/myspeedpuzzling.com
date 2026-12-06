<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A photo of the player's own copy (docs/features/collections/home-collection/README.md) that does not exist - or is
 * somebody else's: the two are never told apart.
 */
final class CopyPhotoNotFound extends NotFoundHttpException
{
}
