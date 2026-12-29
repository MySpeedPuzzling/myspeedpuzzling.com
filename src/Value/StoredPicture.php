<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A picture in the object storage - its key, and its width / height when it could be read.
 */
readonly final class StoredPicture
{
    public function __construct(
        public string $path,
        public null|float $ratio,
    ) {
    }
}
