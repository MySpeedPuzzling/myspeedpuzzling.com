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
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * "The owner lets the viewer see this gallery" (docs/features/galleries.md §2.2) - the CollectionViewer pattern. Rows
 * stay through a switch of the visibility and mean something only while the gallery is `chosen`; a block in either
 * direction outranks them (GalleryAccess) and never deletes them.
 */
#[Entity]
#[UniqueConstraint(columns: ['gallery_id', 'viewer_id'])]
#[Index(columns: ['viewer_id'])]
class GalleryViewer
{
    /** At most this many people per gallery (the collections' and the allow list's cap) */
    public const int MAX_PER_GALLERY = 200;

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
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Gallery $gallery,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $viewer,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $addedAt,
    ) {
        if ($gallery->owner->id->equals($owner->id) === false) {
            throw new \LogicException('Only the owner of a gallery shares it.');
        }

        if ($viewer->id->equals($owner->id)) {
            throw new \LogicException('The owner sees their own gallery anyway.');
        }
    }
}
