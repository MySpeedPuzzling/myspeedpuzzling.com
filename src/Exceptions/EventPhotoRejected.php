<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * The stored file would keep metadata (GPS and the like) after the conversion to a plain JPEG - the upload is refused rather than published (docs/features/galleries.md §4.2).
 */
final class EventPhotoRejected extends UnprocessableEntityHttpException
{
}
