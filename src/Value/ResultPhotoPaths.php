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
     * The cover (`finished_puzzle_photo`) and photos 2-5 (`extra_photos`) only where the viewer may see them - NULL
     * otherwise, so no path reaches the page. Expects `photo_access.visible` (sqlAccessJoin()).
     */
    public static function sqlVisibleColumns(string $alias): string
    {
        return "CASE WHEN photo_access.visible THEN {$alias}.finished_puzzle_photo END AS finished_puzzle_photo,\n"
            . "    CASE WHEN photo_access.visible THEN (SELECT json_agg(rp.path ORDER BY rp.position) FROM result_photo rp WHERE rp.puzzle_solving_time_id = {$alias}.id) END AS extra_photos";
    }

    /**
     * The join sqlVisibleColumns() reads: `$visible` = ResultPhotosVisibility::sqlVisibleToViewer(), asked once per row
     */
    public static function sqlAccessJoin(string $visible): string
    {
        return "LEFT JOIN LATERAL (SELECT {$visible} AS visible) photo_access ON true";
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
