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

/**
 * A slide of an event's stage (docs/features/online-competitions/venue-parts.md §3 "Showing something to everybody"): a
 * picture a host uploaded, converted to a plain JPEG (`path`, private in object storage - OnlineSlideFiles), shown on
 * every device, phones included, also while the video is down. The deck belongs to the event: `position` orders it
 * (0 first), `notBeforeStart` keeps a slide that may hold the puzzle off a day's stage until the first online round of that day has
 * started. A puzzler's page gets only the slide on air, by a link that lives for minutes, never one in advance.
 * Deleted with its file 30 days after the event (PruneOnlineSlides). Written under StageLock only.
 */
#[Entity]
#[Index(columns: ['competition_id', 'position'])]
class OnlineSlide
{
    #[Column(type: Types::INTEGER)]
    public int $position;

    #[Column(type: Types::BOOLEAN, options: ['default' => false])]
    public bool $notBeforeStart = false;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Competition $competition,
        int $position,
        #[Immutable]
        #[Column(length: 255)]
        public string $path,
        #[Immutable]
        #[Column(type: Types::INTEGER)]
        public int $bytes,
        #[Immutable]
        #[Column(type: Types::INTEGER)]
        public int $width,
        #[Immutable]
        #[Column(type: Types::INTEGER)]
        public int $height,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $addedAt,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: true, onDelete: 'SET NULL')]
        public null|Player $addedBy,
    ) {
        $this->position = $position;
    }
}
