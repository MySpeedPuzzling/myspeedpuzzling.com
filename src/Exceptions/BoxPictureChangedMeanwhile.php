<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Exceptions;

use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Somebody gave the puzzle another box picture, or took it away, after the form was loaded - nothing is saved. The form
 * comes back as it was typed and shows the picture there is now, so saving again is a decision about that one.
 */
final class BoxPictureChangedMeanwhile extends UnprocessableEntityHttpException
{
    public function __construct()
    {
        parent::__construct('The box picture was changed while you were editing the puzzle. Nothing is saved yet: look at the one it has now, then save again.');
    }
}
