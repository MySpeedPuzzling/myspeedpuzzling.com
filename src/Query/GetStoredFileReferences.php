<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Which object-storage keys the database still points at. Every column that holds
 * a storage key is checked, so a file is only ever called unreferenced when
 * nothing at all uses it - the safety net for deleting files after the fact.
 *
 * A result's photos: the cover (`puzzle_solving_time.finished_puzzle_photo`) and photos 2-5 (`result_photo`,
 * docs/features/result-photos.md) - a photo moved between the two stays referenced.
 *
 * Competition displays (D-displays-overlays.md §3.2): the design's background picture, every element's `props.path`
 * (image elements - any type, so nothing a display shows is ever called unreferenced) and the rotators' `props.images`.
 * Every display row counts, so a duplicated display keeps the files its source shares with it.
 *
 * Photos of a player's own copy (docs/features/collections/home-collection/README.md): a copied collection item makes
 * new rows on the same objects, so a photo and its thumbnail stay while any `copy_photo` row names them; the public
 * copies shown on a listing are `sell_swap_list_item_photo` rows. (No index on these path columns: the lookups are
 * clean-ups of a few paths, the tables are small next to the ones above.)
 *
 * Photos uploaded to events (docs/features/galleries.md §4.2): `event_photo.path` (unique, so indexed).
 *
 * Photos sent with an unofficial result (docs/features/online-competitions/venue-parts.md §5):
 * `round_unofficial_result.photo_path` (few rows, no index).
 *
 * The pictures of boxes with several puzzles: `puzzle_box.image` (few rows, no index).
 *
 * The stage's slides (venue-parts.md §3): `online_slide.path` (at most 60 per event, no index).
 */
readonly final class GetStoredFileReferences
{
    private const int CHUNK_SIZE = 1000;

    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $paths
     * @return array<string, true> the given paths some row still references
     */
    public function referencedAmong(array $paths): array
    {
        $referenced = [];

        foreach (array_chunk(array_values(array_unique($paths)), self::CHUNK_SIZE) as $chunk) {
            $query = <<<SQL
SELECT avatar AS path FROM player WHERE avatar IN (:paths)
UNION SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE finished_puzzle_photo IN (:paths)
UNION SELECT path FROM result_photo WHERE path IN (:paths)
UNION SELECT image FROM puzzle WHERE image IN (:paths)
UNION SELECT image FROM puzzle_box WHERE image IN (:paths)
UNION SELECT proposed_image FROM puzzle_change_request WHERE proposed_image IN (:paths)
UNION SELECT original_image FROM puzzle_change_request WHERE original_image IN (:paths)
UNION SELECT logo FROM manufacturer WHERE logo IN (:paths)
UNION SELECT logo FROM competition WHERE logo IN (:paths)
UNION SELECT logo FROM competition_series WHERE logo IN (:paths)
UNION SELECT logo FROM organization WHERE logo IN (:paths)
UNION SELECT photo FROM artist WHERE photo IN (:paths)
UNION SELECT logo_path FROM oauth2_client_request WHERE logo_path IN (:paths)
UNION SELECT reference_image FROM online_round WHERE reference_image IN (:paths)
UNION SELECT path FROM copy_photo WHERE path IN (:paths)
UNION SELECT thumbnail_path FROM copy_photo WHERE thumbnail_path IN (:paths)
UNION SELECT path FROM sell_swap_list_item_photo WHERE path IN (:paths)
UNION SELECT path FROM event_photo WHERE path IN (:paths)
UNION SELECT photo_path FROM round_unofficial_result WHERE photo_path IN (:paths)
UNION SELECT path FROM online_slide WHERE path IN (:paths)
UNION SELECT image->>'path' FROM competition_page_section, jsonb_array_elements(CASE WHEN jsonb_typeof(content->'images') = 'array' THEN content->'images' ELSE '[]'::jsonb END) AS image WHERE image->>'path' IN (:paths)
UNION SELECT sponsor->>'logoPath' FROM competition_page_section, jsonb_array_elements(CASE WHEN jsonb_typeof(content->'sponsors') = 'array' THEN content->'sponsors' ELSE '[]'::jsonb END) AS sponsor WHERE sponsor->>'logoPath' IN (:paths)
UNION SELECT design->'canvas'->'background'->'image'->>'path' FROM competition_display WHERE design->'canvas'->'background'->'image'->>'path' IN (:paths)
UNION SELECT element->'props'->>'path' FROM competition_display, jsonb_array_elements(CASE WHEN jsonb_typeof(design->'elements') = 'array' THEN design->'elements' ELSE '[]'::jsonb END) AS element WHERE element->'props'->>'path' IN (:paths)
UNION SELECT image->>'path' FROM competition_display, jsonb_array_elements(CASE WHEN jsonb_typeof(design->'elements') = 'array' THEN design->'elements' ELSE '[]'::jsonb END) AS element, jsonb_array_elements(CASE WHEN jsonb_typeof(element->'props'->'images') = 'array' THEN element->'props'->'images' ELSE '[]'::jsonb END) AS image WHERE image->>'path' IN (:paths)
SQL;

            /** @var list<string> $rows */
            $rows = $this->database
                ->executeQuery($query, ['paths' => $chunk], ['paths' => ArrayParameterType::STRING])
                ->fetchFirstColumn();

            foreach ($rows as $path) {
                $referenced[$path] = true;
            }
        }

        return $referenced;
    }

    public function playerExists(string $playerId): bool
    {
        return $this->database
            ->executeQuery('SELECT 1 FROM player WHERE id = :id', ['id' => $playerId])
            ->fetchOne() !== false;
    }
}
