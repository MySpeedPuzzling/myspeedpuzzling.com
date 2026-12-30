<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\PlayerDisplayName;

/**
 * @phpstan-type FollowedTimesPersonRow array{id: string, name: null|string, code: string, avatar: null|string, country: null|string}
 */
final readonly class FollowedTimesPerson
{
    public function __construct(
        public string $playerId,
        public string $name,
        public null|string $avatar,
        public null|CountryCode $countryCode,
    ) {
    }

    /**
     * @param FollowedTimesPersonRow $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self($row['id'], PlayerDisplayName::of($row['name'], $row['code']), $row['avatar'], CountryCode::fromCode($row['country']));
    }
}
