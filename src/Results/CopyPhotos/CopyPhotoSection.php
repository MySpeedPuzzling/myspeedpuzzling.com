<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\CopyPhotos;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;

/**
 * The photos of one collection item of the signed-in player (templates/copy_photos/_section.html.twig) - built only by
 * CopyPhotoUrls, for the owner. More than CopyPhotoLimits::MAX_PER_ITEM is possible: two items becoming one keep every
 * photo of both (CollectionItemRows::becomeOne()); then nothing more can be added.
 */
readonly final class CopyPhotoSection
{
    /**
     * @param list<CopyPhotoView> $photos in their order
     */
    public function __construct(
        public string $collectionItemId,
        public string $puzzleId,
        public string $puzzleName,
        public array $photos,
        public DateTimeImmutable $urlsMintedAt,
        public DateTimeImmutable $urlsExpireAt,
    ) {
    }

    public function count(): int
    {
        return count($this->photos);
    }

    public function remaining(): int
    {
        return max(0, CopyPhotoLimits::MAX_PER_ITEM - $this->count());
    }

    public function canAdd(): bool
    {
        return $this->remaining() > 0;
    }
}
