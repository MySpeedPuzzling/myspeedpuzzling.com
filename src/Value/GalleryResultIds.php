<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use Ramsey\Uuid\Uuid;

/**
 * The results a gallery request names (docs/features/galleries.md §6.4): `results[]` from the select page's checkboxes
 * or one comma-separated `results` (a link) - uuids only, lower-case, each once, in their order, at most
 * GalleryLimits::MAX_ITEMS
 */
final class GalleryResultIds
{
    /**
     * @return list<string>
     */
    public static function from(mixed $value): array
    {
        $values = is_array($value) ? $value : explode(',', is_string($value) ? $value : '');
        $ids = [];

        foreach ($values as $id) {
            if (is_string($id) && Uuid::isValid(trim($id))) {
                $ids[strtolower(trim($id))] = true;
            }

            if (count($ids) >= GalleryLimits::MAX_ITEMS) {
                break;
            }
        }

        return array_keys($ids);
    }
}
