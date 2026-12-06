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
use LogicException;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * "The owner lets the viewer see this collection" - a collection shared with chosen people ("Only people I choose",
 * docs/features/collections/home-collection/README.md "Sharing with chosen people", D6). One row, one direction,
 * always granted by the owner - the private profile allow list's pattern (PrivateProfileViewer). `collection` null =
 * the owner's main (system) collection. Rows stay while the collection is public or private and mean something only
 * while it is shared; a block in either direction outranks them.
 *
 * Unique per collection and viewer; for the main collection (NULL is never equal to NULL) the migration's partial
 * `custom_collection_viewer_main` (owner_id, viewer_id) WHERE collection_id IS NULL.
 */
#[Entity]
#[UniqueConstraint(columns: ['collection_id', 'viewer_id'])]
#[Index(columns: ['viewer_id'])]
class CollectionViewer
{
    /** At most this many people per collection (the private profile allow list's cap) */
    public const int MAX_PER_COLLECTION = 200;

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
        #[JoinColumn(nullable: true, onDelete: 'CASCADE')]
        public null|Collection $collection,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $viewer,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $addedAt,
    ) {
        if ($collection !== null && $collection->player->id->equals($owner->id) === false) {
            throw new LogicException('Only the owner of a collection shares it.');
        }

        if ($viewer->id->equals($owner->id)) {
            throw new LogicException('The owner sees their own collection anyway.');
        }
    }
}
