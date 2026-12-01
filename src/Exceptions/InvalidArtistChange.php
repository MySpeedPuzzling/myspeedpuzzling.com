<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * A moderator's rename, merge or delete of an artist cannot be done (docs/features/artists/README.md) - checked before
 * anything is changed. The message is shown to the moderator as it is.
 */
final class InvalidArtistChange extends UnprocessableEntityHttpException
{
}
