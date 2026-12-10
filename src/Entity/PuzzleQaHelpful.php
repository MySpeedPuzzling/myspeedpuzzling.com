<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use JetBrains\PhpStorm\Immutable;

/**
 * One player's "Helpful" on an answer or a tip (docs/features/home-feed/phase-5-puzzle-qa.md D-helpful): shown as a count
 * only - no who list. The asker's mark on an answer is the same row ("This helped", lifts the answer, thanks its author).
 */
#[Entity]
class PuzzleQaHelpful
{
    public function __construct(
        #[Id]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public PuzzleQaEntry $entry,
        #[Id]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        #[Immutable]
        public Player $player,
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        #[Immutable]
        public DateTimeImmutable $createdAt,
    ) {
    }
}
