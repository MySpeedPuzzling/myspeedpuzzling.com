<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * The storage did not answer while a display's pictures were copied to another event - nothing was added.
 */
final class DisplayPicturesNotCopied extends ServiceUnavailableHttpException
{
    public function __construct(null|Throwable $previous = null)
    {
        parent::__construct(message: 'The pictures of the display could not be copied', previous: $previous);
    }
}
