<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\PuzzleOriginalImageArchive;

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
 * The private picture of a puzzle only its player sees (docs/features/data-import/unlisted-puzzles.md "Added by hand"):
 * `unlisted_puzzle.picture_path` and `picture_thumbnail_path`, in the same directory as the photos of a copy (no index: few rows).
 *
 * Photos uploaded to events (docs/features/galleries.md §4.2): `event_photo.path` (unique, so indexed).
 *
 * Photos sent with an unofficial result (docs/features/online-competitions/venue-parts.md §5):
 * `round_unofficial_result.photo_path` (few rows, no index).
 *
 * The pictures of boxes with several puzzles: `puzzle_box.image` (few rows, no index).
 *
 * A puzzle's box picture and its further ones (docs/features/puzzle-pictures.md): `puzzle_picture.path` (few rows, no index).
 *
 * The stage's slides (venue-parts.md §3): `online_slide.path` (at most 60 per event, no index).
 *
 * Two questions, kept apart on purpose: `referencedAmong()` = does a row show this file now, `neededByHistoryAmong()` =
 * could somebody still go back to this puzzle picture. A deletion for somebody's privacy or for a secret asks only the
 * first one - a line in a log is no reason to keep such a file.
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
UNION SELECT path FROM puzzle_picture WHERE path IN (:paths)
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
UNION SELECT picture_path FROM unlisted_puzzle WHERE picture_path IN (:paths)
UNION SELECT picture_thumbnail_path FROM unlisted_puzzle WHERE picture_thumbnail_path IN (:paths)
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

    /**
     * Which of these files the puzzles' history still names: the decision log (the picture before and after an edit, an
     * approval, a restore or a change of a box, the archive copy), a change request's archive copy and the snapshots of
     * merges (their box and further pictures too). "Restore this picture" and taking a merge back read the old picture
     * from its old name, so it stays in the storage although no puzzle shows it any more
     * (docs/features/puzzle-approvals.md "Restoring a picture").
     *
     * Only ever answered for puzzle pictures - at the top of the storage or in the originals archive. Files of players,
     * events and online rounds live in folders of their own and are never kept because of a log.
     *
     * Not for the old name of a puzzle that became secret (DeleteObsoletePuzzleImageHandler): that file has to go.
     *
     * Reads both logs whole (no index on names inside JSON): for clean-ups after the fact, never for a page.
     *
     * @param list<string> $paths
     * @return array<string, true> the given paths the history names
     */
    public function neededByHistoryAmong(array $paths): array
    {
        $needed = [];
        $puzzlePictures = array_values(array_unique(array_filter($paths, self::isPuzzlePicture(...))));

        foreach (array_chunk($puzzlePictures, self::CHUNK_SIZE) as $chunk) {
            $query = <<<SQL
SELECT named.path
FROM puzzle_moderation_decision
CROSS JOIN LATERAL (VALUES
    (details->'before'->>'image'),
    (details->'after'->>'image'),
    (details->'before'->>'boxImage'),
    (details->'after'->>'boxImage'),
    (details->>'image'),
    (details->'newBox'->>'image'),
    (details->>'restoredFrom'),
    (details->>'originalArchivePath')
) AS named (path)
WHERE named.path IN (:paths)
UNION SELECT original_archive_path FROM puzzle_change_request WHERE original_archive_path IN (:paths)
UNION SELECT snapshot_before->'survivorPuzzle'->>'image' FROM puzzle_merge_audit WHERE snapshot_before->'survivorPuzzle'->>'image' IN (:paths)
UNION SELECT snapshot_after->'survivorPuzzle'->>'image' FROM puzzle_merge_audit WHERE snapshot_after->'survivorPuzzle'->>'image' IN (:paths)
UNION SELECT merged->>'image' FROM puzzle_merge_audit, json_array_elements(CASE WHEN json_typeof(snapshot_before->'mergedPuzzles') = 'array' THEN snapshot_before->'mergedPuzzles' ELSE '[]'::json END) AS merged WHERE merged->>'image' IN (:paths)
UNION SELECT picture->>'path' FROM puzzle_merge_audit, json_array_elements(CASE WHEN json_typeof(snapshot_before->'migrated'->'puzzlePictures'->'moved') = 'array' THEN snapshot_before->'migrated'->'puzzlePictures'->'moved' ELSE '[]'::json END) AS picture WHERE picture->>'path' IN (:paths)
UNION SELECT picture->>'path' FROM puzzle_merge_audit, json_array_elements(CASE WHEN json_typeof(snapshot_before->'migrated'->'puzzlePictures'->'givenUp') = 'array' THEN snapshot_before->'migrated'->'puzzlePictures'->'givenUp' ELSE '[]'::json END) AS picture WHERE picture->>'path' IN (:paths)
SQL;

            /** @var list<string> $rows */
            $rows = $this->database
                ->executeQuery($query, ['paths' => $chunk], ['paths' => ArrayParameterType::STRING])
                ->fetchFirstColumn();

            foreach ($rows as $path) {
                $needed[$path] = true;
            }
        }

        return $needed;
    }

    private static function isPuzzlePicture(string $path): bool
    {
        return str_contains($path, '/') === false || str_starts_with($path, PuzzleOriginalImageArchive::DIRECTORY . '/');
    }

    public function playerExists(string $playerId): bool
    {
        return $this->database
            ->executeQuery('SELECT 1 FROM player WHERE id = :id', ['id' => $playerId])
            ->fetchOne() !== false;
    }
}
