<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;

/**
 * The old slug of a renamed artist, or the slug of an artist merged away. Artist pages (P4) answer 301 from it to the
 * artist it points at, and GenerateArtistSlug never hands it out again - like ManufacturerSlugRedirect.
 */
#[Entity]
class ArtistSlugRedirect
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column]
        public string $slug,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Artist $artist,
        #[Immutable]
        #[Column]
        public DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * The artist this slug points at was merged too - point straight at the survivor, so a redirect never chains.
     */
    public function artistMergedInto(Artist $into): void
    {
        $this->artist = $into;
    }

    /**
     * A renamed artist got this old slug back: it is the artist's own slug again, no longer a redirect.
     */
    public function pointsAt(Artist $artist): bool
    {
        return $this->artist->id->equals($artist->id);
    }
}
