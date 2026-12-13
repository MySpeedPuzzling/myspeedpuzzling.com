<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;

/**
 * The puzzles whose current picture has no picture-based difficulty estimate yet (docs/features/internal-api.md,
 * "Puzzle difficulty labels and estimates" - the work list of the image pipeline's quick estimates on lily): a shown
 * picture, no `puzzle_difficulty_estimate` row of its fingerprint (none at all, or one of an older picture - a changed
 * picture always gets a new file name). Secret puzzles and pictures are never listed. Usually a few hundred at most:
 * the nightly derive estimates every puzzle it has a picture vector for.
 */
readonly final class GetPuzzlesMissingDifficultyEstimate
{
    public const int DEFAULT_PAGE_LIMIT = 200;

    public const int MAX_PAGE_LIMIT = 500;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * A page in puzzle id order (keyset: `after` = the last puzzle id of the previous page).
     *
     * @return array{items: list<array{puzzleId: string, imageFingerprint: string, piecesCount: int, manufacturerId: null|string, addedAt: null|DateTimeImmutable}>, nextCursor: null|string}
     */
    public function page(int $limit, null|string $after): array
    {
        $limit = max(1, min($limit, self::MAX_PAGE_LIMIT));
        $fingerprint = PuzzleImageFingerprint::sql('p.image');
        $parameters = [
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            'limit' => $limit,
        ];
        $afterCondition = '';

        if ($after !== null) {
            $afterCondition = 'AND p.id > :after';
            $parameters['after'] = strtolower($after);
        }

        $rows = $this->database->executeQuery(
            <<<SQL
SELECT p.id AS puzzle_id, {$fingerprint} AS image_fingerprint, p.pieces_count, p.manufacturer_id, p.added_at
FROM puzzle p
LEFT JOIN puzzle_difficulty_estimate e ON e.puzzle_id = p.id AND e.image_fingerprint = {$fingerprint}
WHERE p.image IS NOT NULL
    AND e.puzzle_id IS NULL
    AND (p.hide_until IS NULL OR p.hide_until <= :now)
    AND (p.hide_image_until IS NULL OR p.hide_image_until <= :now)
    {$afterCondition}
ORDER BY p.id
LIMIT :limit
SQL,
            $parameters,
        )->fetchAllAssociative();

        $items = [];

        foreach ($rows as $row) {
            assert(is_string($row['puzzle_id']) && is_string($row['image_fingerprint']));
            assert(is_int($row['pieces_count']));
            assert($row['manufacturer_id'] === null || is_string($row['manufacturer_id']));
            assert($row['added_at'] === null || is_string($row['added_at']));

            $items[] = [
                'puzzleId' => strtolower($row['puzzle_id']),
                'imageFingerprint' => $row['image_fingerprint'],
                'piecesCount' => $row['pieces_count'],
                'manufacturerId' => $row['manufacturer_id'],
                'addedAt' => $row['added_at'] !== null ? new DateTimeImmutable($row['added_at']) : null,
            ];
        }

        return [
            'items' => $items,
            'nextCursor' => count($items) === $limit ? $items[$limit - 1]['puzzleId'] : null,
        ];
    }
}
