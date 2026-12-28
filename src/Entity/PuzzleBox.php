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
use SpeedPuzzling\Web\Value\LanguageTag;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleSearchKeys;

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

    /**
     * The other names, in order: [{name, language}], null = none - read them as alternativeNames(), change them with
     * changeNames(). The same shape and the same rules as a puzzle's (docs/features/puzzle-names/README.md)
     *
     * @var null|list<array{name: string, language: null|string}>
     */
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(type: Types::JSONB, nullable: true)]
    public null|array $alternativeNames = null;

    // BCP 47 language of the main name when it is not English, null = English or not known
    #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
    #[Column(length: 16, nullable: true)]
    public null|string $nameLanguage = null;

    // PuzzleSearchKeys::boxNames() of all its names, what a typed search is compared with (PuzzleTextSearch)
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
        PuzzleNames $alternativeNames = new PuzzleNames(),
        null|string $nameLanguage = null,
    ) {
        $this->changeNames($name, $nameLanguage, $alternativeNames);
    }

    public function alternativeNames(): PuzzleNames
    {
        return PuzzleNames::fromArray($this->alternativeNames ?? []);
    }

    /**
     * The names as PuzzleBoxContents checked them
     */
    public function changeNames(string $name, null|string $nameLanguage, PuzzleNames $alternativeNames): void
    {
        $alternativeNames = $alternativeNames->cleanedFor($name);

        $this->name = $name;
        $this->nameLanguage = LanguageTag::ofMainTitle($nameLanguage);
        $this->alternativeNames = $alternativeNames->isEmpty() ? null : $alternativeNames->toArray();
        $this->refreshSearchKey();
    }

    /**
     * After the fold or the key's shape changed (RebuildPuzzleSearchKeysConsoleCommand)
     */
    public function refreshSearchKey(): void
    {
        $this->nameKey = PuzzleSearchKeys::boxNames($this->name, $this->alternativeNames());
    }

    public function change(EanList $eans, int $puzzlesCount): void
    {
        $this->ean = $eans->toStored();
        $this->puzzlesCount = $puzzlesCount;
    }

    public function changePicture(null|string $image): void
    {
        $this->image = $image;
    }
}
