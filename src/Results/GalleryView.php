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
        /** The owner's language (`player.locale`) - the card is drawn in it (§5.3); null = English */
        public null|string $ownerLocale = null,
        /** Null also for a private owner whose profile the viewer may not see */
        public null|string $ownerCountry = null,
    ) {
    }

    /**
     * The photo wall of an owner who never shared it - no row yet (the first "Share my photos" creates it). Only for the
     * owner's own page (`photo_wall`): what the link would show and how many photos go out by it are the guest's view,
     * which needs nothing of the row but its owner. Never linked: it has no token.
     */
    public static function photoWallNotSharedYet(string $ownerId, null|string $ownerName, string $ownerCode, null|string $ownerAvatar, bool $ownerIsPrivate, null|string $ownerLocale, DateTimeImmutable $now): self
    {
        return new self(
            galleryId: '',
            source: GallerySource::PhotoWall,
            visibility: GalleryVisibility::OnlyMe,
            title: null,
            description: null,
            shareToken: '',
            linkStoppedAt: null,
            coverSolvingTimeId: null,
            linkSharedWhilePrivate: false,
            hiddenByModerators: false,
            updatedAt: $now,
            ownerId: $ownerId,
            ownerName: $ownerName,
            ownerCode: $ownerCode,
            ownerAvatar: $ownerAvatar,
            ownerIsPrivate: $ownerIsPrivate,
            viewerId: $ownerId,
            blockedEitherWay: false,
            viewerOnAllowList: false,
            viewerChosen: false,
            ownerLocale: $ownerLocale,
        );
    }

    public function exists(): bool
    {
        return $this->galleryId !== '';
    }

    /**
     * Anyone with the link opens it right now: shared by link and - for a private owner - confirmed by them (§3.2). A
     * private owner's link they shared before turning private is "Paused" until they confirm or stop.
     */
    public function linkWorks(): bool
    {
        return $this->exists()
            && $this->visibility === GalleryVisibility::Link
            && $this->hiddenByModerators === false
            && ($this->ownerIsPrivate === false || $this->linkSharedWhilePrivate);
    }

    /**
     * Shared by link, but the owner turned private after sharing: the link answers 404 until they confirm or stop (§3.2)
     */
    public function linkPaused(): bool
    {
        return $this->exists()
            && $this->visibility === GalleryVisibility::Link
            && $this->ownerIsPrivate
            && $this->linkSharedWhilePrivate === false;
    }

    /**
     * Stopped with "Stop sharing" - the owner may "Use the old link again" (D15)
     */
    public function linkStopped(): bool
    {
        return $this->exists() && $this->visibility === GalleryVisibility::OnlyMe && $this->linkStoppedAt !== null;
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
