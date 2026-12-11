<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Doctrine\HalfvecDoctrineType;
use SpeedPuzzling\Web\Value\ImageAnalyzer;
use SpeedPuzzling\Web\Value\Siglip2Embedding;

/**
 * A puzzle picture's SigLIP 2 embedding as a pgvector `halfvec(1152)`, for nearest-neighbour search in SQL
 * (`ORDER BY embedding <=> :q`, docs/features/insights/ai-opportunities/05-pgvector.md). A copy of the vector of the
 * stored PuzzleImageAnalysis of the same puzzle and analyzer (`embed_siglip2` = the artwork crop, `embed_siglip2_full`
 * = the whole picture) - one row per puzzle and analyzer, kept in step by PuzzleEmbeddingWriter when an analysis is
 * stored and by the backfill (BackfillPuzzleEmbeddingsHandler).
 *
 * `analyzerVersion` and `imageFingerprint` are the analysis's: a row whose fingerprint is not the puzzle's current one
 * (PuzzleImageFingerprint) describes an older picture - readers compare it, like every reader of the analyses, and the
 * next analysis of the new picture replaces it. Deleted with the puzzle.
 */
#[Entity]
#[UniqueConstraint(columns: ['puzzle_id', 'analyzer'])]
class PuzzleEmbedding
{
    /**
     * @param list<float> $embedding
     */
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[ManyToOne]
        #[JoinColumn(nullable: false, onDelete: 'CASCADE')]
        public Puzzle $puzzle,
        #[Immutable]
        #[Column(length: 32, enumType: ImageAnalyzer::class)]
        public ImageAnalyzer $analyzer,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 50)]
        public string $analyzerVersion,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(length: 64)]
        public string $imageFingerprint,
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: HalfvecDoctrineType::NAME, length: Siglip2Embedding::DIMENSIONS)]
        public array $embedding,
        // When the app last wrote the vector
        #[Immutable(Immutable::PRIVATE_WRITE_SCOPE)]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $updatedAt,
    ) {
    }

    /**
     * Whether it was written from an analysis of the same analyzer version and picture (the backfill's test - a re-push
     * of the same version may still carry another vector, PuzzleEmbeddingWriter compares that too).
     */
    public function mirrors(string $analyzerVersion, string $imageFingerprint): bool
    {
        return $this->analyzerVersion === $analyzerVersion && $this->imageFingerprint === $imageFingerprint;
    }

    /**
     * A newer analysis of the same puzzle and analyzer (a new picture, a new version of the analyzer) - replaces the
     * vector whole.
     *
     * @param list<float> $embedding
     */
    public function replace(
        string $analyzerVersion,
        string $imageFingerprint,
        array $embedding,
        DateTimeImmutable $updatedAt,
    ): void {
        $this->analyzerVersion = $analyzerVersion;
        $this->imageFingerprint = $imageFingerprint;
        $this->embedding = $embedding;
        $this->updatedAt = $updatedAt;
    }
}
