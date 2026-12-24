<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

readonly final class PuzzleNeedingImprovement
{
    public function __construct(
        public string $puzzleId,
        public string $puzzleName,
        public null|string $puzzleImage,
        /** The picture in its own shape: whether it shows the puzzle is judged on the whole of it */
        public null|float $puzzleImageRatio,
        public int $piecesCount,
        public null|string $manufacturerName,
        public int $solvedTimesCount,
        public bool $eanMissing,
        /** A player's proposal with an EAN waits for a moderator */
        public bool $eanProposed,
        /** The current picture's crop_trust analysis marks its resolution (low resolution artwork, small original) and no moderator found it fine */
        public bool $imageNeedsImprovement,
        /** The current picture may not show the puzzle and no moderator confirmed it - only ever true for moderating viewers */
        public bool $wrongPicture,
        /** A player's proposal with a new photo waits for a moderator */
        public bool $imageProposed,
        /** The puzzle's picture (the artwork found in the photo) in pixels - the current picture's `artwork` analysis; null when not analysed */
        public null|int $imageWidth = null,
        public null|int $imageHeight = null,
        /** The artwork is only a part of a bigger photo (a box, a table) - "too small in the photo" rather than "low resolution" */
        public bool $imagePartOfPhoto = false,
        /** The whole file is big enough, only the artwork found in it is not - the pipeline may have found a wrong part, a moderator can say so; only ever true for moderating viewers */
        public bool $resolutionToCheck = false,
    ) {
    }
}
