<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\OrganizationLending;

use DateTimeImmutable;
use SpeedPuzzling\Web\Results\ClubsBorrowAnswer;
use SpeedPuzzling\Web\Value\BorrowRequestItemStatus;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * One puzzle somebody asked an organization for, as its team reads it (GetOrganizationAsks). Whoever asks is named also when
 * private - asking was their consent - and neither shown by their picture nor linked. A puzzle a competition keeps secret from
 * the reader by now has no id, name or picture.
 */
final readonly class OrganizationAsk
{
    public function __construct(
        public string $itemId,
        public string $requestId,
        public BorrowRequestItemStatus $status,
        public null|string $puzzleId,
        public null|string $puzzleName,
        public null|int $piecesCount,
        public null|string $manufacturerName,
        public null|string $image,
        private null|string $askerName,
        private string $askerCode,
        public null|string $note,
        public DateTimeImmutable $askedAt,
        public null|ClubsBorrowAnswer $answer,
        // The organization's collection to lend it from, once the team said yes
        public null|string $lendFromCollectionId,
        // Lent out by the organization at this moment
        public bool $isOut,
        // How many people have an open ask of this puzzle, this one among them
        public int $openAskers,
        // A yes that librarians may have given, and no chat with the asker yet
        public bool $nobodyWrote = false,
    ) {
    }

    public function askerDisplayName(): string
    {
        return PlayerDisplayName::of($this->askerName, $this->askerCode);
    }
}
