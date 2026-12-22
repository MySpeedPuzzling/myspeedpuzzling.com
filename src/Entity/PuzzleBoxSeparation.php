<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * A moderator's answer "separate boxes, same barcode" about a group of puzzles (docs/features/multi-box/README.md). It is
 * about these puzzles, never about the barcode: another puzzle with the same barcode is still undecided. Two puzzles
 * confirmed in one box later are in that box - the box wins over an older answer.
 */
#[Entity]
class PuzzleBoxSeparation
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $decidedAt,
        // No foreign key - the answer outlives the moderator's account, the decision log has their name
        #[Immutable]
        #[Column(type: UuidType::NAME)]
        public UuidInterface $decidedById,
    ) {
    }
}
