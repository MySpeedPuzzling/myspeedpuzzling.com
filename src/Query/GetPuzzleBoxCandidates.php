<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Results\PuzzleBoxCandidate;
use SpeedPuzzling\Web\Value\PuzzleBoxSuggestionSource;
use SpeedPuzzling\Web\Value\PuzzleSecrecy;

/**
 * Barcodes on several puzzles of one brand where a name ("2 of 4", "Day 7", "4-in-1") or the text on the photo of the box
 * ("4 x 500", the image pipeline's box_text) says that there are several inside - or where every one of them has another
 * barcode too: sold alone and in the box ("Happy Days No6"). The shared barcode alone says too little: most of the ~980 on
 * production are separate boxes, one of them 44 of them.
 *
 * For the nightly job only - it reads every barcode (0.27 s on production, 2026-12-22, 87 groups).
 */
readonly final class GetPuzzleBoxCandidates
{
    private const string NAME_SAYS_SO = 'advent|calendar|countdown|kalend|\d\s?[x×]\s?\d{2,4}|multi ?(pack|box)|box image|\d ?/ ?\d|\d of \d|\d+[- ]in[- ]\d';

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<PuzzleBoxCandidate>
     */
    public function all(): array
    {
        $notSecret = PuzzleSecrecy::sqlNotSecret('p');
        $rows = $this->database->fetchAllAssociative(<<<SQL
WITH code AS MATERIALIZED (
    SELECT DISTINCT p.id, p.name, p.manufacturer_id, btrim(c) AS ean
    FROM puzzle p
    CROSS JOIN LATERAL unnest(string_to_array(p.ean, ',')) AS c
    WHERE p.ean IS NOT NULL AND p.manufacturer_id IS NOT NULL AND btrim(c) ~ '^[0-9]{7,14}$' AND {$notSecret}
), shared AS (
    SELECT code.*,
        count(*) OVER (PARTITION BY ean, manufacturer_id) AS puzzles,
        count(*) OVER (PARTITION BY id) AS barcodes
    FROM code
), said AS (
    SELECT
        shared.id, shared.ean, shared.manufacturer_id, shared.barcodes,
        shared.name ~* :nameSaysSo AS name_says,
        EXISTS (
            SELECT 1 FROM puzzle_image_analysis analysis
            WHERE analysis.puzzle_id = shared.id AND analysis.analyzer = 'box_text' AND jsonb_typeof(analysis.result -> 'multiPack') = 'object'
        ) AS box_says
    FROM shared
    WHERE puzzles BETWEEN 2 AND :maxPuzzles
)
SELECT string_agg(id::text, ',' ORDER BY id) AS puzzle_ids, bool_or(name_says) AS name_says, bool_or(box_says) AS box_says
FROM said
GROUP BY ean, manufacturer_id
HAVING bool_or(name_says OR box_says) OR bool_and(barcodes > 1)
ORDER BY min(id::text)
SQL, [
            'nameSaysSo' => self::NAME_SAYS_SO,
            'maxPuzzles' => PuzzleBox::MAX_PUZZLES,
            'now' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]);

        return array_map(static function (array $row): PuzzleBoxCandidate {
            /** @var array{puzzle_ids: string, name_says: bool, box_says: bool} $row */
            return new PuzzleBoxCandidate(
                explode(',', $row['puzzle_ids']),
                match (true) {
                    $row['name_says'] => PuzzleBoxSuggestionSource::PuzzleNames,
                    $row['box_says'] => PuzzleBoxSuggestionSource::BoxText,
                    default => PuzzleBoxSuggestionSource::OtherBarcodes,
                },
            );
        }, $rows);
    }
}
