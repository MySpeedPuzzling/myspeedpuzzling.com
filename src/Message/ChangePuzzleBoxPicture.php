<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A moderator gives a box its picture: an uploaded photo, the picture one of its puzzles has, or the photo somebody
 * proposed for one of them - the first that is there. None of them = the box has no picture.
 */
readonly final class ChangePuzzleBoxPicture
{
    public function __construct(
        public string $boxId,
        public string $moderatorId,
        public null|UploadedFile $photo = null,
        public null|string $pictureOfPuzzleId = null,
        public null|string $proposedInChangeRequestId = null,
    ) {
    }
}
