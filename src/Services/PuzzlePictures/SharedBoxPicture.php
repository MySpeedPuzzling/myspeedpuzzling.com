<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzlePictures;

use SpeedPuzzling\Web\Results\PuzzleBoxView;

/**
 * A puzzle without a box picture of its own shows the one of the box it is sold in with others - when it is in one box
 * only, else nobody knows which (docs/features/puzzle-pictures.md). Never copied: it is changed on the box.
 */
final class SharedBoxPicture
{
    /**
     * @param list<PuzzleBoxView> $boxes GetPuzzleBoxes::ofPuzzle(), which leaves the picture out while a puzzle inside is hidden
     */
    public static function boxOf(array $boxes): null|PuzzleBoxView
    {
        return count($boxes) === 1 && $boxes[0]->image !== null ? $boxes[0] : null;
    }
}
