<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use SpeedPuzzling\Web\Value\CollectionColor;
use SpeedPuzzling\Web\Value\CollectionIcon;
use SpeedPuzzling\Web\Value\CollectionLook;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;

/**
 * One collection of an organization on its page (docs/features/collections/organization-collections.md), read in the
 * page's own statement (GetOrganization::bySlug()). `holderId` is there for CollectionAccess::canView() alone - never
 * rendered: the page does not tell who holds it (O13). The count is of the open puzzles (OpenCollectionItem).
 */
final readonly class OrganizationCollectionLink
{
    public function __construct(
        public string $id,
        public string $name,
        public CollectionVisibility $visibility,
        public string $holderId,
        public int $puzzleCount,
        public CollectionLook $look,
    ) {
    }

    /**
     * @return list<self>
     */
    public static function listFromJson(mixed $json): array
    {
        if (!is_string($json) || $json === '') {
            return [];
        }

        $rows = json_decode($json, true);

        if (!is_array($rows)) {
            return [];
        }

        $links = [];

        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || !is_string($row['name'] ?? null) || !is_string($row['holder_id'] ?? null)) {
                continue;
            }

            $visibility = CollectionVisibility::tryFrom(is_string($row['visibility'] ?? null) ? $row['visibility'] : '');

            if ($visibility === null) {
                continue;
            }

            $links[] = new self(
                id: $row['id'],
                name: $row['name'],
                visibility: $visibility,
                holderId: $row['holder_id'],
                puzzleCount: is_int($row['count'] ?? null) ? $row['count'] : 0,
                look: CollectionLook::of(
                    CollectionType::Owned,
                    is_string($row['icon'] ?? null) ? CollectionIcon::tryFrom($row['icon']) : null,
                    is_string($row['color'] ?? null) ? CollectionColor::tryFrom($row['color']) : null,
                ),
            );
        }

        return $links;
    }
}
