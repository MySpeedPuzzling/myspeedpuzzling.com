<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;

/**
 * The box picture a puzzle shows now, for who suggests another one (BoxPictureToSuggest).
 */
readonly final class BoxPictureNow
{
    /**
     * @param null|string $path Null for none yet
     * @param bool $ofSharedBox It belongs to the box the puzzle is sold in with others (SharedBoxPicture)
     */
    public function __construct(
        public null|string $path = null,
        public bool $ofSharedBox = false,
    ) {
    }

    /**
     * What "This picture is wrong" sends: which picture the player saw. Null = no tick - there is none, or it is the shared
     * box's, which belongs to the box and not to this puzzle.
     */
    public function fingerprint(): null|string
    {
        return $this->path !== null && $this->ofSharedBox === false ? PuzzleImageFingerprint::of($this->path) : null;
    }
}
