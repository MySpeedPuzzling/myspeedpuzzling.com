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
 * "This person looks after this one collection of the organization" (docs/features/collections/organization-collections.md
 * O23): a librarian adds, removes, lends, takes back and edits the look of that collection and has no right anywhere else
 * in the organization. Chosen by the organization's team; none = the team alone, which always keeps its rights. The rows
 * go when the collection leaves the organization. What a librarian may do is CollectionAccess's to say.
 */
#[Entity]
#[UniqueConstraint(columns: ['collection_id', 'player_id'])]
#[Index(columns: ['player_id'])]
class CollectionLibrarian
{
    /** At most this many per collection */
    public const int MAX_PER_COLLECTION = 50;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Collection $collection,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $addedAt,
    ) {
        if ($collection->organization === null) {
            throw new LogicException('Only an organization\'s collection has librarians.');
        }
    }
}
