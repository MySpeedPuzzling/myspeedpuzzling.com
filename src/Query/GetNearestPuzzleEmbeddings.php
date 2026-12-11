<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\NearestPuzzleEmbedding;
use SpeedPuzzling\Web\Value\ImageAnalyzer;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;

/**
 * The puzzles whose artwork is nearest to a puzzle's (`embed_siglip2`, cosine distance over puzzle_embedding,
 * docs/features/insights/ai-opportunities/05-pgvector.md). **Nothing in the UI calls it yet** - it is the read the
 * next features ("puzzles like this", word search, taste model) start from, and the tests' proof that the HNSW index
 * and the filters work together.
 *
 * Only what a public puzzle listing may show: approved puzzles whose page and picture are not hidden now
 * (hide_until / hide_image_until - a competition's secret puzzle, a placeholder before its reveal; the vector *is* the
 * picture), and only embeddings of the picture each puzzle has now (the analyses' "current" rule, the fingerprint).
 * The same holds for the puzzle asked about: a hidden, unapproved or stale one has no neighbours. The analyzer is a
 * literal so the planner matches the partial index `custom_puzzle_embedding_siglip2_hnsw`; pgvector's iterative scan
 * (on by default since 1.0) keeps reading the index until `limit` rows pass the filters.
 */
readonly final class GetNearestPuzzleEmbeddings
{
    public const int MAX_LIMIT = 100;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<NearestPuzzleEmbedding> nearest first
     */
    public function toPuzzle(string $puzzleId, int $limit): array
    {
        if (Uuid::isValid($puzzleId) === false) {
            return [];
        }

        $analyzer = ImageAnalyzer::EmbedSiglip2->value;
        $sourceVisible = self::sqlShown('sp');
        $candidateVisible = self::sqlShown('p');
        $sourceFingerprint = PuzzleImageFingerprint::sql('sp.image');
        $candidateFingerprint = PuzzleImageFingerprint::sql('p.image');

        // The source vector is a scalar subquery (one InitPlan, a parameter of the index scan's ORDER BY); the candidate's
        // puzzle checks are a correlated subquery, never a join: joined, the fingerprint equality across the two tables
        // made the planner expect 1 row and sort every embedding (seq scan, 150-260 ms on 20k rows) instead of walking
        // the HNSW index, which pgvector's iterative scan filters row by row (1.5-3 ms) - docs/database-indexes.md
        $sourceVector = <<<SQL
(SELECT se.embedding
    FROM puzzle_embedding se
    JOIN puzzle sp ON sp.id = se.puzzle_id
    WHERE se.puzzle_id = :puzzleId
        AND se.analyzer = '{$analyzer}'
        AND se.image_fingerprint = {$sourceFingerprint}
        AND {$sourceVisible})
SQL;

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT e.puzzle_id, e.embedding <=> {$sourceVector} AS distance
FROM puzzle_embedding e
WHERE e.analyzer = '{$analyzer}'
    AND e.puzzle_id <> :puzzleId
    AND {$sourceVector} IS NOT NULL
    AND COALESCE((
        SELECT {$candidateVisible} AND e.image_fingerprint = {$candidateFingerprint}
        FROM puzzle p
        WHERE p.id = e.puzzle_id
    ), false)
ORDER BY distance
LIMIT :limit
SQL,
            [
                'puzzleId' => strtolower($puzzleId),
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
                'limit' => max(1, min($limit, self::MAX_LIMIT)),
            ],
        );

        $nearest = [];

        foreach ($rows as $row) {
            assert(is_string($row['puzzle_id']) && is_numeric($row['distance']));
            $nearest[] = new NearestPuzzleEmbedding($row['puzzle_id'], (float) $row['distance']);
        }

        return $nearest;
    }

    private static function sqlShown(string $puzzleAlias): string
    {
        return "({$puzzleAlias}.approved = true"
            . " AND ({$puzzleAlias}.hide_until IS NULL OR {$puzzleAlias}.hide_until <= CAST(:now AS timestamp))"
            . " AND ({$puzzleAlias}.hide_image_until IS NULL OR {$puzzleAlias}.hide_image_until <= CAST(:now AS timestamp)))";
    }
}
