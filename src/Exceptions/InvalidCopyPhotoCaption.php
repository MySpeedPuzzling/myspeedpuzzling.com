<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A caption of a photo of the player's own copy is at most CopyPhotoLimits::CAPTION_MAX characters of plain text.
 */
final class InvalidCopyPhotoCaption extends UnprocessableEntityHttpException
{
}
