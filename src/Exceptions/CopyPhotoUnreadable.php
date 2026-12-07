<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A photo of the player's own copy that is no picture the server can read (not an image, a broken file) - nothing is
 * stored.
 */
final class CopyPhotoUnreadable extends UnprocessableEntityHttpException
{
    public function __construct(null|\Throwable $previous = null)
    {
        parent::__construct('The photo could not be read.', $previous);
    }
}
