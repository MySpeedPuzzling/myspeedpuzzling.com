<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\ImageAnalyzer;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;

/**
 * The backfill's work list (BackfillPuzzleEmbeddingsHandler): puzzles whose puzzle_embedding row of one analyzer is
 * not the mirror of their current analysis - a current analysis without an embedding, or with one of another
 * analyzer version or picture; or an embedding left without a current analysis (the puzzle got a new picture and no
 * analysis of it yet, the analysis is gone). "Current" is the analyses' one rule: the analysis's fingerprint is the
 * fingerprint of the picture the puzzle has now (GetPuzzleImageAnalyses, `onlyCurrent`). A puzzle whose page or
 * picture is hidden now is left alone - neither written nor deleted - like the intake, which takes no analysis of a
 * hidden image; readers of the embeddings filter hiding anyway.
 *
 * Compares versions and fingerprints, never the vectors: a vector read back from halfvec is not bit for bit the
 * float list the writer would decode, and comparing them would rewrite every row on every run.
 */
readonly final class GetPuzzleEmbeddingsOutOfSync
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Puzzle ids in id order after $after (keyset), at most $limit.
     *
     * @return list<string>
     */
    public function page(ImageAnalyzer $analyzer, null|string $after, int $limit): array
    {
        $fingerprint = PuzzleImageFingerprint::sql('p.image');

        /** @var list<string> $puzzleIds */
        $puzzleIds = $this->database->fetchFirstColumn(
            <<<SQL
SELECT p.id
FROM puzzle p
LEFT JOIN puzzle_image_analysis a ON a.puzzle_id = p.id AND a.analyzer = :analyzer AND a.image_fingerprint = {$fingerprint}
LEFT JOIN puzzle_embedding e ON e.puzzle_id = p.id AND e.analyzer = :analyzer
WHERE (a.id IS NOT NULL OR e.id IS NOT NULL)
    AND (a.id IS NULL OR e.id IS NULL OR e.analyzer_version <> a.analyzer_version OR e.image_fingerprint <> a.image_fingerprint)
    AND (p.hide_until IS NULL OR p.hide_until <= CAST(:now AS timestamp))
    AND (p.hide_image_until IS NULL OR p.hide_image_until <= CAST(:now AS timestamp))
    AND p.id > CAST(:after AS uuid)
ORDER BY p.id
LIMIT :limit
SQL,
            [
                'analyzer' => $analyzer->value,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'after' => $after ?? '00000000-0000-0000-0000-000000000000',
                'limit' => max(1, $limit),
            ],
        );

        return $puzzleIds;
    }
}
