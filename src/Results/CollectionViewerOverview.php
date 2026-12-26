<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CollectionLevel;
use SpeedPuzzling\Web\Value\CountryCode;

/**
 * One person a collection is shared with, for its owner's "Who can see this collection" page.
 */
readonly final class CollectionViewerOverview
{
    public function __construct(
        public string $playerId,
        public string $playerCode,
        public null|string $playerName,
        public null|CountryCode $playerCountry,
        public null|string $playerAvatar,
        // The owner's profile is public, or this person is on its allow list - otherwise they can not open it yet
        public bool $seesProfile,
        // Private to the owner (PrivateProfileAccess): name, country and picture are null - a masked row
        public bool $isPrivate = false,
        // What the owner lets them do (it counts for nothing while the owner has no membership - CollectionAccess)
        public CollectionLevel $level = CollectionLevel::See,
        // What Undo gives back (docs/features/undo.md)
        public null|DateTimeImmutable $addedAt = null,
    ) {
    }

    /**
     * @param array{
     *     player_id: string,
     *     player_code: string,
     *     player_name: null|string,
     *     player_country: null|string,
     *     player_avatar: null|string,
     *     is_private?: bool,
     *     level?: string,
     *     sees_profile: bool,
     *     added_at?: string,
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self(
            playerId: $row['player_id'],
            playerCode: $row['player_code'],
            playerName: $row['player_name'],
            playerCountry: CountryCode::fromCode($row['player_country']),
            playerAvatar: $row['player_avatar'],
            seesProfile: $row['sees_profile'],
            isPrivate: $row['is_private'] ?? false,
            level: CollectionLevel::tryFrom($row['level'] ?? '') ?? CollectionLevel::See,
            addedAt: isset($row['added_at']) ? new DateTimeImmutable($row['added_at']) : null,
        );
    }
}
