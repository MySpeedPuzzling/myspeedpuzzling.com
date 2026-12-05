<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CountryCode;

/**
 * The organization an event, edition or series belongs to - what an "Organized by" link, a crumb and the events page
 * search need (docs/features/organizations/README.md). It rides on the statement each page runs anyway. `isPublic` =
 * IsOrganizationPubliclyVisible: only then do others see the link. `countryCode`, `region` and `logo` only from the
 * statements that select them (the events page's occurrences and series - its organizer cards, docs/features/events-page/
 * README.md "Organizers").
 */
readonly final class OrganizationRef
{
    public function __construct(
        public string $id,
        public string $name,
        public null|string $shortName,
        public string $slug,
        public bool $isPublic,
        public null|CountryCode $countryCode = null,
        public null|string $region = null,
        public null|string $logo = null,
    ) {
    }

    /**
     * From the `{prefix}id`, `{prefix}name`, `{prefix}short_name`, `{prefix}slug` and `{prefix}public` columns (+ the optional
     * `{prefix}country_code`, `{prefix}region`, `{prefix}logo`) - null when the row has no organization.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row, string $prefix = 'organization_'): null|self
    {
        $id = $row[$prefix . 'id'] ?? null;

        if (is_string($id) === false || $id === '') {
            return null;
        }

        $shortName = $row[$prefix . 'short_name'] ?? null;
        $public = $row[$prefix . 'public'] ?? false;

        return new self(
            id: $id,
            name: is_string($row[$prefix . 'name'] ?? null) ? $row[$prefix . 'name'] : '',
            shortName: is_string($shortName) && $shortName !== '' ? $shortName : null,
            slug: is_string($row[$prefix . 'slug'] ?? null) ? $row[$prefix . 'slug'] : '',
            isPublic: $public === true || $public === 't' || $public === '1' || $public === 'true' || $public === 1,
            countryCode: CountryCode::fromCode(self::nonEmpty($row[$prefix . 'country_code'] ?? null)),
            region: self::nonEmpty($row[$prefix . 'region'] ?? null),
            logo: self::nonEmpty($row[$prefix . 'logo'] ?? null),
        );
    }

    private static function nonEmpty(mixed $value): null|string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
