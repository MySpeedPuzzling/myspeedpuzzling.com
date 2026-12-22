<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\HandledOutsideTransaction;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * One more photo for a saved result, added from the picture editor (docs/features/result-picture.md "A new photo joins the
 * result"). Checked, stripped and stored like any photo of the result - seconds of ImageMagick and object storage, so
 * outside any transaction - then put behind the photos already there by AppendResultPhoto.
 *
 * `token` is made by the browser, once per photo: the same photo sent again (a lost answer) is stored once.
 *
 * The handler answers true when the photo is on the result, false when it could not be kept (no picture, five photos
 * already).
 */
readonly final class AddPhotoToResult implements HandledOutsideTransaction
{
    public const string TOKEN_PATTERN = '[0-9a-f]{32}';

    public function __construct(
        public string $solvingTimeId,
        public string $playerId,
        public UploadedFile $photo,
        public string $token,
        // Many photos at once (an import's): the caller looks at the achievements once, at the end
        public bool $achievementsLater = false,
        // Never beside a photo that is there already - also one that came a moment ago
        public bool $onlyWithoutPhoto = false,
    ) {
    }
}
