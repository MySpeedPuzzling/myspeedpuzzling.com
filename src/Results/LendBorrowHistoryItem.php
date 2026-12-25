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
        // As recorded: a first loan names no giver (it is the owner), a club's side of a loan nobody at all
        public null|HistoryPerson $from,
        public null|HistoryPerson $to,
        public null|HistoryPerson $owner,
        public DateTimeImmutable $transferredAt,
        public bool $isActive,
    ) {
    }

    public function giver(): null|HistoryPerson
    {
        return $this->from ?? ($this->transferType === TransferType::InitialLend ? $this->owner : null);
    }

    public function receiver(): null|HistoryPerson
    {
        return $this->to ?? ($this->transferType === TransferType::Return ? $this->owner : null);
    }

    /**
     * The end of the key lend_borrow.history.sentence.* that says to this player what happened - the puzzle came from them,
     * to them, or went between two others. Null when the person it needs is not known (a club's side)
     */
    public function sentenceFor(string $playerId): null|string
    {
        $giver = $this->giver();
        $receiver = $this->receiver();
        $fromThem = $giver?->is($playerId) === true;
        $toThem = $receiver?->is($playerId) === true;

        return match ($this->transferType) {
            TransferType::InitialLend => $toThem
                ? ($giver !== null ? 'borrowed' : null)
                : ($receiver !== null ? 'lent' : null),
            TransferType::Pass => match (true) {
                $fromThem => $receiver !== null ? 'passed_by_you' : null,
                $toThem => $giver !== null ? 'passed_to_you' : null,
                default => $giver !== null && $receiver !== null ? 'passed' : null,
            },
            TransferType::Return => $fromThem
                ? ($receiver !== null ? 'returned_by_you' : null)
                : ($giver !== null ? 'returned' : null),
        };
    }

    public function hasForeignOwner(string $playerId): bool
    {
        return $this->owner !== null && $this->owner->is($playerId) === false;
    }
}
