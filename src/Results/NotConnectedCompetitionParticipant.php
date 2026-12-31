<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CountryCode;

readonly final class NotConnectedCompetitionParticipant
{
    public function __construct(
        public string $id,
        public string $name,
        public null|CountryCode $countryCode,
        /** The organisers hid the name (hidden-names.md) - nobody can pick it as theirs */
        public bool $isNameHidden = false,
    ) {
    }

    /**
     * @param array{
     *     id: string,
     *     name: string,
     *     country: null|string,
     *     name_hidden: bool,
     * } $row
     */
    public static function fromDatabaseRow(array $row): self
    {
        return new self(
            id: $row['id'],
            name: $row['name'],
            countryCode: CountryCode::fromCode($row['country']),
            isNameHidden: $row['name_hidden'],
        );
    }
}
