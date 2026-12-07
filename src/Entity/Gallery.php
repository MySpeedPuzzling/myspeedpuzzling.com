<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Index;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\GallerySource;
use SpeedPuzzling\Web\Value\GalleryVisibility;
use SpeedPuzzling\Web\Value\OnlineToken;

/**
 * A player's gallery (docs/features/galleries.md §2.2): an album of their own finishes (`album`, with GalleryItem rows)
 * or their photo wall (`photo_wall`, every result they show to others - at most one per player, the partial unique
 * index `custom_gallery_one_photo_wall`). Who sees it: GalleryAccess.
 *
 * The share token appears only on the share surfaces (`/g/`, the gallery page, the card) - every owner route is keyed by
 * the id (D15). Entering "Anyone with the link" takes a new token, unless the owner reuses the old one right after a
 * stop (`link_stopped_at`), so a token once shown on the profile never silently turns into a link.
 */
#[Entity]
#[Index(columns: ['owner_id', 'source'])]
class Gallery
{
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::STRING, length: OnlineToken::LENGTH, unique: true)]
    public string $shareToken;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $linkStoppedAt = null;

    /** null = the first item */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[ManyToOne]
    #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
    public null|PuzzleSolvingTime $coverSolvingTime = null;

    /** A private owner confirmed the warning for this link (§3.2) - cleared when the visibility leaves `link` */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $linkSharedWhilePrivate = false;

    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    public null|DateTimeImmutable $hiddenByModeratorsAt = null;

    /** Feeds the card's version */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::DATETIME_IMMUTABLE)]
    public DateTimeImmutable $updatedAt;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $owner,
        #[Immutable]
        #[Column(type: Types::STRING, length: 20, enumType: GallerySource::class)]
        public GallerySource $source,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING, length: 80, nullable: true)]
        public null|string $title,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING, length: 500, nullable: true)]
        public null|string $description,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::STRING, length: 20, enumType: GalleryVisibility::class)]
        public GalleryVisibility $visibility,
        string $shareToken,
        bool $privateOwnerConfirmed,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $createdAt,
    ) {
        if ($source === GallerySource::PhotoWall && ($title !== null || $description !== null)) {
            throw new \LogicException('The photo wall has no title or description of its own.');
        }

        self::assertTokenShape($shareToken);
        self::assertVisibilityFits($source, $visibility);

        $this->shareToken = $shareToken;
        $this->linkSharedWhilePrivate = $visibility === GalleryVisibility::Link && $privateOwnerConfirmed;
        $this->updatedAt = $createdAt;
    }

    public function rename(null|string $title, null|string $description, DateTimeImmutable $now): void
    {
        if ($this->source === GallerySource::PhotoWall) {
            throw new \LogicException('The photo wall has no title or description of its own.');
        }

        $this->title = $title;
        $this->description = $description;
        $this->touch($now);
    }

    /**
     * Entering `link` from any other state takes `$newToken` - unless it is null and the owner reuses the old token
     * while `link_stopped_at` is set (D15). Leaving `link` drops the private owner's confirmation; leaving it for
     * `only_me` remembers the stop, and staying on `only_me` (a second "Stop sharing", the same form sent twice) keeps it.
     * Any other change forgets the stop.
     */
    public function changeVisibility(GalleryVisibility $visibility, bool $privateOwnerConfirmed, null|string $newToken, DateTimeImmutable $now): void
    {
        self::assertVisibilityFits($this->source, $visibility);
        $wasLink = $this->visibility === GalleryVisibility::Link;

        if ($visibility === GalleryVisibility::Link && $wasLink === false) {
            if ($newToken !== null) {
                self::assertTokenShape($newToken);
                $this->shareToken = $newToken;
            } elseif ($this->linkStoppedAt === null) {
                throw new \LogicException('Only a link stopped before may be used again - a new link takes a new token.');
            }
        }

        $this->linkStoppedAt = match (true) {
            $wasLink && $visibility === GalleryVisibility::OnlyMe => $now,
            $this->visibility === GalleryVisibility::OnlyMe && $visibility === GalleryVisibility::OnlyMe => $this->linkStoppedAt,
            default => null,
        };
        $this->linkSharedWhilePrivate = $visibility === GalleryVisibility::Link
            && ($privateOwnerConfirmed || ($wasLink && $this->linkSharedWhilePrivate));
        $this->visibility = $visibility;
        $this->touch($now);
    }

    /**
     * A new token: the old link (and its card, its report proof) stops working
     */
    public function resetLink(string $token, DateTimeImmutable $now): void
    {
        self::assertTokenShape($token);

        $this->shareToken = $token;
        $this->linkStoppedAt = null;
        $this->touch($now);
    }

    public function pickCover(null|PuzzleSolvingTime $cover, DateTimeImmutable $now): void
    {
        $this->coverSolvingTime = $cover;
        $this->touch($now);
    }

    public function hideByModerators(DateTimeImmutable $now): void
    {
        $this->hiddenByModeratorsAt ??= $now;
        $this->touch($now);
    }

    public function showAgainByModerators(DateTimeImmutable $now): void
    {
        $this->hiddenByModeratorsAt = null;
        $this->touch($now);
    }

    /**
     * The items changed - the card is drawn again
     */
    public function touch(DateTimeImmutable $now): void
    {
        $this->updatedAt = $now;
    }

    private static function assertTokenShape(string $token): void
    {
        if (OnlineToken::looksValid($token) === false) {
            throw new \InvalidArgumentException('A gallery link token is an OnlineToken.');
        }
    }

    private static function assertVisibilityFits(GallerySource $source, GalleryVisibility $visibility): void
    {
        if ($source === GallerySource::PhotoWall && in_array($visibility, [GalleryVisibility::Link, GalleryVisibility::OnlyMe], true) === false) {
            throw new \LogicException('The photo wall is shared by link or not at all.');
        }
    }
}
