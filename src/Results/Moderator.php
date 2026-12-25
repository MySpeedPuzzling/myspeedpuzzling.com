<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;

readonly final class Moderator
{
    public function __construct(
        public string $playerId,
        public null|string $playerName,
        public string $playerCode,
        public null|CountryCode $playerCountry,
        public null|string $playerAvatar,
        /** A private profile: named on the admins' page, but without a face or a flag */
        public bool $isPrivate,
        public DateTimeImmutable $moderatorSince,
        public int $reviewedChangeRequests,
        public int $reviewedMergeRequests,
        public null|DateTimeImmutable $lastReviewAt,
        public int $karma = 0,
        public null|DateTimeImmutable $agreedAt = null,
    ) {
    }

    /**
     * @param array{
     *     player_id: string,
     *     player_name: null|string,
     *     player_code: string,
     *     player_country: null|string,
     *     player_avatar: null|string,
     *     player_private: bool,
     *     moderator_since: string,
     *     reviewed_change_requests: int|string,
     *     reviewed_merge_requests: int|string,
     *     last_review_at: null|string,
     *     karma?: int|string,
     *     agreed_at?: null|string,
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self(
            playerId: $row['player_id'],
            playerName: $row['player_name'],
            playerCode: $row['player_code'],
            playerCountry: CountryCode::fromCode($row['player_country']),
            playerAvatar: $row['player_avatar'],
            isPrivate: $row['player_private'],
            moderatorSince: new DateTimeImmutable($row['moderator_since']),
            reviewedChangeRequests: (int) $row['reviewed_change_requests'],
            reviewedMergeRequests: (int) $row['reviewed_merge_requests'],
            lastReviewAt: $row['last_review_at'] !== null ? new DateTimeImmutable($row['last_review_at']) : null,
            karma: (int) ($row['karma'] ?? 0),
            agreedAt: isset($row['agreed_at']) ? new DateTimeImmutable($row['agreed_at']) : null,
        );
    }
}
