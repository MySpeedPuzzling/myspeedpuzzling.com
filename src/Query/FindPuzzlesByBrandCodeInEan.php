<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Value\BrandCodeInEan;
use SpeedPuzzling\Web\Value\BrandCodeList;

/**
 * "Is it this one?" on a missed scan (docs/features/barcode-scanner/missed-scan-suggestions.md): the puzzles of the
 * scanned code's brand that have no EAN yet and whose brand code is the article number the code carries
 * (BrandCodeInEan). The brand comes from our brands' own EAN prefixes (GetManufacturers::allByEanPrefix()), so a
 * duplicated brand counts too. Read side as the barcode lookup itself (SearchPuzzle::allByEan()): a puzzle hidden by
 * `hide_until` or with a secret picture is never suggested, and a box confirmed to have no barcode is not this one.
 */
readonly final class FindPuzzlesByBrandCodeInEan
{
    private const int LIMIT = 5;

    // Rows read before the exact rule decides - the fragment filter lets a few look-alikes through
    private const int CANDIDATES = 50;

    public function __construct(
        private Connection $database,
        private GetManufacturers $getManufacturers,
        private GetPuzzleOverview $getPuzzleOverview,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<PuzzleOverview> most solved first
     */
    public function byScannedCode(string $code): array
    {
        $brandCode = BrandCodeInEan::fromScannedCode($code);

        if ($brandCode === null) {
            return [];
        }

        $manufacturerIds = array_map(
            static fn (array $manufacturer): string => $manufacturer['manufacturer_id'],
            // The whole code, as the scanner's brand detection reads it: a brand may hold a longer prefix than the rule's
            $this->getManufacturers->allByEanPrefix($brandCode->digits),
        );

        if ($manufacturerIds === []) {
            return [];
        }

        $candidates = self::CANDIDATES;

        $query = <<<SQL
SELECT puzzle.id, puzzle.identification_number
FROM puzzle
LEFT JOIN puzzle_statistics ps ON ps.puzzle_id = puzzle.id
WHERE puzzle.manufacturer_id IN (:manufacturerIds)
    -- No EAN yet: the code key holds an e: line for every barcode number (PuzzleSearchKeys::codes())
    AND strpos(puzzle.search_codes, E'\ne:') = 0
    AND puzzle.search_codes LIKE :fragment
    AND puzzle.ean_absent_confirmed_at IS NULL
    AND (puzzle.hide_until IS NULL OR puzzle.hide_until <= :now::timestamp)
    AND (puzzle.hide_image_until IS NULL OR puzzle.hide_image_until <= :now::timestamp)
ORDER BY COALESCE(ps.solved_times_count, 0) DESC, puzzle.id
LIMIT {$candidates}
SQL;

        /** @var list<array{id: string, identification_number: null|string}> $rows */
        $rows = $this->database->executeQuery($query, [
            'manufacturerIds' => $manufacturerIds,
            'fragment' => '%' . $brandCode->searchFragment() . '%',
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ], [
            'manufacturerIds' => ArrayParameterType::STRING,
        ])->fetchAllAssociative();

        $ids = [];

        foreach ($rows as $row) {
            foreach (BrandCodeList::tokens($row['identification_number']) as $token) {
                if ($brandCode->matches($token)) {
                    $ids[] = $row['id'];
                    break;
                }
            }

            if (count($ids) === self::LIMIT) {
                break;
            }
        }

        $overviews = $this->getPuzzleOverview->byIds($ids);

        // byIds() keys by id in no promised order - keep the most solved first
        return array_values(array_filter(array_map(
            static fn (string $id): null|PuzzleOverview => $overviews[$id] ?? null,
            $ids,
        )));
    }
}
