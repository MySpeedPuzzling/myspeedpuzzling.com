<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;

/**
 * One person an album is shared with, for its owner's "Who can see it" page (`gallery_sharing`,
 * docs/features/galleries.md §6.2)
 */
readonly final class GalleryViewerOverview
{
    public function __construct(
        public string $playerId,
        public string $playerCode,
        public null|string $playerName,
        public null|CountryCode $playerCountry,
        public null|string $playerAvatar,
        /** The owner's profile is public, or this person is on its allow list - otherwise they cannot open it (§3.2) */
        public bool $seesProfile,
        /** Private to the owner (PrivateProfileAccess): name, country and picture are null - a masked row */
        public bool $isPrivate = false,
        /** What Undo gives back (docs/features/undo.md) */
        public null|DateTimeImmutable $addedAt = null,
    ) {
    }
}
