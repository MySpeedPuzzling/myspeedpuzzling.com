<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The field "The box" beside the photos of a result as the add/edit form opens (Services\ResultPhotos\ResultBoxPhoto).
 */
readonly final class ResultBoxPhotoState
{
    public function __construct(
        // The suggestion's id, made with the form: the same form sent twice files one
        public string $suggestionId,
        // The puzzle the form opens with, null while none is chosen or a new one is typed
        public null|string $puzzleId,
        // Whether the box of that puzzle is asked for - for a puzzle chosen later the page asks (box_photo_asked)
        public bool $asked,
        // The photo of a refused save
        public null|ResultPhotoTile $kept,
        public bool $lost,
    ) {
    }
}
