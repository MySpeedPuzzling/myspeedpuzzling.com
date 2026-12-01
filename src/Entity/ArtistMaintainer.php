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
 * A player who looks after an artist's page (docs/features/artists/README.md "P6") - several per artist, like an
 * organization's team. Made only by an admin's approval of a claim (ApproveArtistClaimHandler), removed by an admin or
 * by the maintainer leaving (RemoveArtistMaintainerHandler); goes with the artist or the player. An artist merged
 * into another one hands its maintainers over (ArtistMerger) - its own id, so the move is an update.
 */
#[Entity]
#[UniqueConstraint(columns: ['artist_id', 'player_id'])]
#[Index(columns: ['player_id'])]
class ArtistMaintainer
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Artist $artist,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Player $player,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $since,
    ) {
    }

    /**
     * The artist was merged into another one (ArtistMerger) - the maintainer looks after the survivor now.
     */
    public function artistMergedInto(Artist $survivor): void
    {
        $this->artist = $survivor;
    }
}
