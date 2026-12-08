<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;

/**
 * Which of these results may go into the owner's album (docs/features/galleries.md §4.1 `AddResultsToGallery`, D3) -
 * one statement: the owner's own (tracker or a member of its pair/team - ResultPhotosVisibility::sqlEditableBy()), with
 * a cover photo, not an imported event result. Whether it is shown to others is not asked: an item of a private result
 * stays in the album, greyed for the owner and absent for everybody else.
 */
readonly final class GetGalleryEligibleResults
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $resultIds
     * @return list<string> the eligible ones, lower-case, in the order given, each once
     */
    public function among(string $ownerId, array $resultIds): array
    {
        $ids = [];

        foreach ($resultIds as $resultId) {
            if (Uuid::isValid($resultId)) {
                $ids[strtolower($resultId)] = true;
            }
        }

        if ($ids === [] || Uuid::isValid($ownerId) === false) {
            return [];
        }

        $editable = ResultPhotosVisibility::sqlEditableBy('pst', ':ownerId');
        $query = <<<SQL
SELECT pst.id
FROM puzzle_solving_time pst
WHERE pst.id IN (:ids)
    AND pst.finished_puzzle_photo IS NOT NULL
    AND pst.created_via IS DISTINCT FROM 'event_import'
    AND {$editable}
SQL;

        /** @var list<string> $found */
        $found = $this->database->fetchFirstColumn($query, [
            'ids' => array_keys($ids),
            'ownerId' => strtolower($ownerId),
        ], [
            'ids' => ArrayParameterType::STRING,
        ]);

        $eligible = array_flip(array_map(strtolower(...), $found));

        return array_values(array_filter(array_keys($ids), static fn (string $id): bool => isset($eligible[$id])));
    }

    /**
     * "New gallery" with the finishes "Add to gallery" picked (NewGalleryController): how many of them go in (among()),
     * and how many photos of those a guest with the link would see - the N of a private owner's warning (D5, §6.6). The
     * shown rule is GetGalleryManageItems' "shown" (GalleryItemState::Shown: a tracker, not needing verification, the
     * everyone fragment), counting the cover and the extra photos like the owner's page.
     *
     * @param list<string> $resultIds
     * @return array{int, int} [finishes that go in, photos shown to a guest with the link]
     */
    public function countsForNewGallery(string $ownerId, array $resultIds): array
    {
        $eligible = $this->among($ownerId, $resultIds);

        if ($eligible === []) {
            return [0, 0];
        }

        $shown = ResultPhotosVisibility::sqlShownInOwnersGalleryToEveryone('pst', 'puzzle', ':ownerId');
        $query = <<<SQL
SELECT COALESCE(SUM(1 + (SELECT COUNT(*) FROM result_photo rp WHERE rp.puzzle_solving_time_id = pst.id)), 0)
FROM puzzle_solving_time pst
JOIN puzzle ON puzzle.id = pst.puzzle_id
WHERE pst.id IN (:ids)
    AND pst.player_id IS NOT NULL
    AND pst.suspicious = false
    AND {$shown}
SQL;

        $photos = $this->database->fetchOne($query, [
            'ids' => $eligible,
            'ownerId' => strtolower($ownerId),
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ], [
            'ids' => ArrayParameterType::STRING,
        ]);

        assert(is_int($photos) || is_string($photos));

        return [count($eligible), (int) $photos];
    }
}
