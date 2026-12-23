<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\TransferType;

readonly final class LendBorrowHistoryItem
{
    public function __construct(
        public string $transferId,
        public null|string $puzzleId,
        public null|string $puzzleName,
        public null|int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        public null|float $imageRatio,
        public TransferType $transferType,
        public null|string $fromPlayerId,
        // *PlayerIsPrivate: named to the other side all the same - only their profile and player card are closed
        public null|string $fromPlayerName,
        public bool $fromPlayerIsPrivate,
        public null|string $toPlayerId,
        public null|string $toPlayerName,
        public bool $toPlayerIsPrivate,
        public null|string $ownerPlayerId,
        public null|string $ownerPlayerName,
        public bool $ownerPlayerIsPrivate,
        public DateTimeImmutable $transferredAt,
        public bool $isActive,
    ) {
    }
}
