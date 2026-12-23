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
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\SearchText;

/**
 * One box in a shop that holds several puzzles - "Happy Days No6" with 4 x 500 pieces, or an advent calendar
 * (docs/features/multi-box/README.md). A row exists only for a box a moderator confirmed: a shared barcode alone proves
 * nothing (brands print one barcode on dozens of separate boxes), and a puzzle sold alone has no box here.
 *
 * The brand is that of its puzzles and is not repeated here - a merged brand would leave it stale.
 */
#[Entity]
class PuzzleBox
{
    public const int NAME_MAX_LENGTH = 255;
    public const int MAX_PUZZLES = 100;

    // SearchText::fold() of the name, what a typed search is compared with (PuzzleTextSearch)
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::TEXT)]
    public string $nameKey;

    // The photo of the box - on the box and never on its puzzles, which keep their own pictures. A key in the object
    // storage, random: it shows every puzzle inside, also one that may become secret later (PuzzleBoxPictures)
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(nullable: true)]
    public null|string $image = null;

    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: self::NAME_MAX_LENGTH)]
        public string $name,
        // The barcodes printed on the box, stored like Puzzle::$ean (EanList). A code only one of its puzzles has is
        // that puzzle's own and does not belong here
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(nullable: true)]
        public null|string $ean,
        // How many puzzles are inside - may be more than the catalogue knows
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::SMALLINT)]
        public int $puzzlesCount,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $confirmedAt,
        // No foreign key - the box outlives the moderator's account, the decision log has their name
        #[Immutable]
        #[Column(type: UuidType::NAME)]
        public UuidInterface $confirmedById,
    ) {
        $this->nameKey = SearchText::fold($name);
    }

    public function change(string $name, EanList $eans, int $puzzlesCount): void
    {
        $this->name = $name;
        $this->nameKey = SearchText::fold($name);
        $this->ean = $eans->toStored();
        $this->puzzlesCount = $puzzlesCount;
    }

    public function changePicture(null|string $image): void
    {
        $this->image = $image;
    }
}
