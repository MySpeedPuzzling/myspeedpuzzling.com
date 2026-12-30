<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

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
}
