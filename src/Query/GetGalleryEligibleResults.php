<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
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
}
