<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A result's photos 2-5 as the read queries aggregate them (docs/features/result-photos.md): `extra_photos`, a JSON
 * array of `result_photo.path` in position order (SQL_COLUMN). Display goes through the stripped imgproxy presets only,
 * and only to whoever the cover is shown to.
 */
final class ResultPhotoPaths
{
    /**
     * Only results with a cover can have more photos - no probe of the table for the others.
     */
    public static function sqlColumn(string $alias): string
    {
        return "CASE WHEN {$alias}.finished_puzzle_photo IS NOT NULL THEN (SELECT json_agg(rp.path ORDER BY rp.position) FROM result_photo rp WHERE rp.puzzle_solving_time_id = {$alias}.id) END AS extra_photos";
    }

    /**
     * @return list<string>
     */
    public static function fromJson(mixed $json): array
    {
        if (is_string($json) === false || $json === '') {
            return [];
        }

        $decoded = json_decode($json, true);

        if (is_array($decoded) === false) {
            return [];
        }

        return array_values(array_filter($decoded, is_string(...)));
    }
}
