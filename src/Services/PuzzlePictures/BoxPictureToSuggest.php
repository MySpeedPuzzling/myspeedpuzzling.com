<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzlePictures;

use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetPuzzlePictures;
use SpeedPuzzling\Web\Query\IsPuzzleKeptSecret;
use SpeedPuzzling\Web\Results\BoxPictureNow;

/**
 * "Picture of the box" of "Suggest a change" (docs/features/puzzle-pictures.md "What players do").
 */
readonly final class BoxPictureToSuggest
{
    public function __construct(
        private GetPuzzlePictures $getPuzzlePictures,
        private GetPuzzleBoxes $getPuzzleBoxes,
        private IsPuzzleKeptSecret $isPuzzleKeptSecret,
    ) {
    }

    /**
     * What the field shows as the picture of today - null = no field at all: the puzzle or its picture is hidden, and a box
     * says the name, the brand and the number. Its organisers get none either, the handler refuses one (PuzzleBoxPicture).
     */
    public function now(string $puzzleId): null|BoxPictureNow
    {
        if ($this->getPuzzlePictures->mayShow($puzzleId) === false || $this->isPuzzleKeptSecret->byId($puzzleId)) {
            return null;
        }

        $own = $this->getPuzzlePictures->boxPicture($puzzleId);

        if ($own !== null) {
            return new BoxPictureNow($own->path);
        }

        $sharedBox = SharedBoxPicture::boxOf($this->getPuzzleBoxes->ofPuzzle($puzzleId));

        return new BoxPictureNow($sharedBox?->image, ofSharedBox: $sharedBox !== null);
    }
}
