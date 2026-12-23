<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * One puzzle of a ScannedBoxChoice. Goes to the browser as JSON.
 */
readonly final class ScannedBoxTile
{
    /**
     * @param string $number What stands in the tile of a box of numbers
     * @param null|string $time The viewer's best solo time
     */
    public function __construct(
        public string $id,
        public string $name,
        public null|string $label,
        public string $number,
        public null|string $image,
        public bool $solved,
        public null|string $time,
    ) {
    }
}
