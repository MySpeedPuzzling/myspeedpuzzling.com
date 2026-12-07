<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\GallerySource;
use SpeedPuzzling\Web\Value\GalleryVisibility;

/**
 * One gallery as one viewer meets it (docs/features/galleries.md §5.1): the gallery, its owner, and - folded into the
 * same statement for `$viewerId` - whether a block stands between the two (either direction, whoever wrote it), whether
 * the viewer is on the owner's allow list (a block outranks it) and whether the owner chose the viewer for it.
 * GalleryAccess decides from this row alone, with no further statement - and only for the viewer it was read for.
 */
readonly final class GalleryView
{
    public function __construct(
        public string $galleryId,
        public GallerySource $source,
        public GalleryVisibility $visibility,
        public null|string $title,
        public null|string $description,
        public string $shareToken,
        public null|DateTimeImmutable $linkStoppedAt,
        public null|string $coverSolvingTimeId,
        public bool $linkSharedWhilePrivate,
        public bool $hiddenByModerators,
        public DateTimeImmutable $updatedAt,
        public string $ownerId,
        public null|string $ownerName,
        public string $ownerCode,
        public null|string $ownerAvatar,
        public bool $ownerIsPrivate,
        /** The viewer the three flags below were read for - null = a guest */
        public null|string $viewerId,
        public bool $blockedEitherWay,
        public bool $viewerOnAllowList,
        public bool $viewerChosen,
    ) {
    }

    public function isOwnedBy(null|string $playerId): bool
    {
        return $playerId !== null && strtolower($playerId) === strtolower($this->ownerId);
    }

    /**
     * The flags were read for the owner themselves
     */
    public function isOwnersView(): bool
    {
        return $this->isOwnedBy($this->viewerId);
    }
}
