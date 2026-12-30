<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\PreviouslyOwned;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Value\HowPuzzleLeft;

/**
 * One "Previously owned" entry of the signed-in player (docs/features/collections/home-collection/README.md "Selling and
 * swapping") as their own list and sheet show it - the sale's price and counterparty come from the sold/swapped
 * history row it links to (null once that row is gone). Carries none of the owner's values: those come from
 * GetPreviouslyOwnedPuzzleValues, for the sheet only.
 */
readonly final class PreviouslyOwnedRow
{
    /**
     * @param list<string> $collectionNames as they were when it left - the main collection as Collection::SYSTEM_ID
     */
    public function __construct(
        public string $entryId,
        public string $puzzleId,
        public string $puzzleName,
        public int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        public null|float $imageRatio,
        public HowPuzzleLeft $how,
        public DateTimeImmutable $leftAt,
        public int $copies,
        public null|float $price,
        public null|string $currency,
        public null|string $buyerPlayerId,
        public null|string $buyerPlayerName,
        public null|string $buyerPlayerCode,
        public null|string $buyerName,
        // Sold with the whole box: price and buyer are of all its puzzles
        public null|string $boxName,
        public int $photoCount,
        public null|string $comment,
        public array $collectionNames,
        public null|DateTimeImmutable $ownedSince,
    ) {
    }

    public static function isMainCollection(string $name): bool
    {
        return $name === Collection::SYSTEM_ID;
    }

    public function hasCounterparty(): bool
    {
        return $this->buyerPlayerId !== null || ($this->buyerName !== null && $this->buyerName !== '');
    }
}
