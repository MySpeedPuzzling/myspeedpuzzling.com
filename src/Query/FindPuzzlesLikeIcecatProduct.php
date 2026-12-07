<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Results\IcecatProduct;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Services\PuzzleTextSearch;

/**
 * "Looks like…" (docs/features/barcode-scanner/missed-scan-suggestions.md, "Open Icecat"): the catalogue's puzzles of
 * the brand Open Icecat names for a scanned code that are that product - its brand code, or its name (similar) with
 * its piece count. The brand is ours by the code's EAN prefix or by its exact name (trim + case, as
 * ManufacturerResolver compares a typed brand). Read side as the barcode lookup: never a hidden puzzle nor one with a
 * secret picture.
 */
readonly final class FindPuzzlesLikeIcecatProduct
{
    private const int LIMIT = 5;
    private const float NAME_SIMILARITY = 0.6;

    public function __construct(
        private Connection $database,
        private GetManufacturers $getManufacturers,
        private GetPuzzleOverview $getPuzzleOverview,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Our brands the product belongs to: by the scanned code's prefix, else by the brand's name.
     *
     * @return list<array{id: string, name: string}>
     */
    public function brands(string $scannedCode, IcecatProduct $product): array
    {
        $brands = [];

        foreach ($this->getManufacturers->allByEanPrefix($scannedCode) as $manufacturer) {
            $brands[$manufacturer['manufacturer_id']] = ['id' => $manufacturer['manufacturer_id'], 'name' => $manufacturer['manufacturer_name']];
        }

        if ($brands !== []) {
            return array_values($brands);
        }

        $query = <<<SQL
SELECT manufacturer.id, manufacturer.name
FROM manufacturer
WHERE lower(regexp_replace(btrim(manufacturer.name), '\s+', ' ', 'g')) = :name
ORDER BY manufacturer.approved DESC, manufacturer.id
LIMIT 3
SQL;

        /** @var list<array{id: string, name: string}> $rows */
        $rows = $this->database->executeQuery($query, [
            'name' => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $product->brand) ?? '')),
        ])->fetchAllAssociative();

        return $rows;
    }

    /**
     * @param list<string> $manufacturerIds
     *
     * @return list<PuzzleOverview> brand code matches first, then the most similar name
     */
    public function byProduct(IcecatProduct $product, array $manufacturerIds): array
    {
        if ($manufacturerIds === []) {
            return [];
        }

        $codeLine = $product->brandCode !== null ? PuzzleTextSearch::brandCodeLine($product->brandCode) : null;
        $folded = $product->name !== null ? PuzzleTextSearch::foldedName($product->name) : '';
        $byName = $folded !== '' && $product->piecesCount !== null;

        if ($codeLine === null && $byName === false) {
            return [];
        }

        $tests = [];

        if ($codeLine !== null) {
            $tests[] = "strpos(puzzle.search_codes, :codeLine) > 0";
        }

        if ($byName) {
            $tests[] = '(puzzle.pieces_count = :pieces AND ' . PuzzleTextSearch::nameSimilarity('puzzle', ':folded') . ' >= :similarity)';
        }

        // A puzzle without codes has a NULL key - NULL would sort first in DESC
        $codeMatch = $codeLine !== null ? 'COALESCE(strpos(puzzle.search_codes, :codeLine) > 0, false)' : 'false';
        $similarity = $byName ? PuzzleTextSearch::nameSimilarity('puzzle', ':folded') : '0';
        $where = implode(' OR ', $tests);
        $limit = self::LIMIT;

        $query = <<<SQL
SELECT puzzle.id
FROM puzzle
WHERE puzzle.manufacturer_id IN (:manufacturerIds)
    AND ({$where})
    AND (puzzle.hide_until IS NULL OR puzzle.hide_until <= :now::timestamp)
    AND (puzzle.hide_image_until IS NULL OR puzzle.hide_image_until <= :now::timestamp)
ORDER BY {$codeMatch} DESC, COALESCE({$similarity}, 0) DESC, puzzle.id
LIMIT {$limit}
SQL;

        $parameters = [
            'manufacturerIds' => $manufacturerIds,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ];

        if ($codeLine !== null) {
            $parameters['codeLine'] = "\nc:" . $codeLine . "\n";
        }

        if ($byName) {
            $parameters['pieces'] = $product->piecesCount;
            $parameters['folded'] = $folded;
            $parameters['similarity'] = self::NAME_SIMILARITY;
        }

        /** @var list<string> $ids */
        $ids = $this->database->executeQuery($query, $parameters, [
            'manufacturerIds' => ArrayParameterType::STRING,
        ])->fetchFirstColumn();

        $overviews = $this->getPuzzleOverview->byIds($ids);

        return array_values(array_filter(array_map(
            static fn (string $id): null|PuzzleOverview => $overviews[$id] ?? null,
            $ids,
        )));
    }
}
