<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * A profile's photo row (docs/features/result-photos.md "As built: phase 3"): the first photos of the player's results
 * shown to the viewer, newest first, and how many there are in all ("Photos · N", the "+N" tile)
 */
readonly final class SharedResultPhotosStrip
{
    /**
     * @param list<SharedResultPhoto> $photos
     */
    public function __construct(
        public array $photos,
        public int $count,
    ) {
    }

    public static function none(): self
    {
        return new self([], 0);
    }

    public function hasAny(): bool
    {
        return $this->photos !== [];
    }

    /**
     * @return list<SharedResultPhotoGroup>
     */
    public function groups(): array
    {
        return SharedResultPhotoGroup::group($this->photos);
    }
}
