<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventCollection;

use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\ListingType;

/**
 * One person bringing a puzzle (docs/features/collections/event-collections.md). `playerId` null = masked: somebody whose
 * profile is private and who is not in the event's list of participants, or - for the event's team - somebody a block
 * stands between. Nothing of a masked person is here, so nothing of them can reach the markup; the entry's own id is what
 * removing and reporting go by.
 *
 * @phpstan-type BringerJsonRow array{
 *     entry_id: string,
 *     player_id: null|string,
 *     player_name: null|string,
 *     player_code: null|string,
 *     player_country: null|string,
 *     mine: bool,
 *     listing_type: null|string,
 *     listing_event_id: null|string,
 * }
 */
readonly final class EventCollectionBringer
{
    public function __construct(
        public string $entryId,
        public null|string $playerId,
        public null|string $playerName,
        public null|string $playerCode,
        public null|CountryCode $playerCountry,
        public bool $isMine,
        /** They marked their marketplace listing of this puzzle as brought here ("For sale here") */
        public null|ListingType $listingType,
        public null|string $listingEventId,
    ) {
    }

    /**
     * @param BringerJsonRow $row
     */
    public static function fromJsonRow(array $row): self
    {
        return new self(
            entryId: $row['entry_id'],
            playerId: $row['player_id'],
            playerName: $row['player_name'],
            playerCode: $row['player_code'],
            playerCountry: CountryCode::fromCode($row['player_country']),
            isMine: $row['mine'],
            listingType: $row['listing_type'] !== null ? ListingType::tryFrom($row['listing_type']) : null,
            listingEventId: $row['listing_event_id'],
        );
    }

    public function isMasked(): bool
    {
        return $this->playerId === null;
    }
}
