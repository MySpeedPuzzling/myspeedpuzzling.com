<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * An event photo is added only once its uploader confirmed they may publish it (docs/features/galleries.md §4.4) - the
 * confirmation is kept on the row (`rights_confirmed_at`).
 */
final class EventPhotoRightsNotConfirmed extends UnprocessableEntityHttpException
{
}
