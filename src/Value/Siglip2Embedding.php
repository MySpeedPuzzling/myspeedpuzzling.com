<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Exceptions\InvalidEmbeddingPayload;

/**
 * The vector of a stored `embed_siglip2` / `embed_siglip2_full` analysis (its `result`, image-taxonomy.md §11):
 * `schema` 1, `dtype` "f16", `dim` 1152, `vector` = base64 of 1152 little-endian half floats. fromAnalysisResult() checks
 * every one of those, decodes, and refuses what pgvector would refuse (NaN, ±infinity) or what has no direction (all
 * zeros - the cosine distance would be NaN). The pipeline L2-normalises the vectors; the cosine distance does not need
 * it, so `norm` is not checked.
 */
final readonly class Siglip2Embedding
{
    public const int DIMENSIONS = 1152;

    public const int SCHEMA = 1;

    public const string DTYPE = 'f16';

    /**
     * @param list<float> $vector
     */
    private function __construct(
        public array $vector,
    ) {
    }

    public static function isEmbeddingAnalyzer(ImageAnalyzer $analyzer): bool
    {
        return $analyzer === ImageAnalyzer::EmbedSiglip2 || $analyzer === ImageAnalyzer::EmbedSiglip2Full;
    }

    /**
     * @param array<string, mixed> $result
     *
     * @throws InvalidEmbeddingPayload
     */
    public static function fromAnalysisResult(array $result): self
    {
        if (($result['schema'] ?? null) !== self::SCHEMA) {
            throw new InvalidEmbeddingPayload('schema is not ' . self::SCHEMA);
        }

        if (($result['dtype'] ?? null) !== self::DTYPE) {
            throw new InvalidEmbeddingPayload('dtype is not ' . self::DTYPE);
        }

        if (($result['dim'] ?? null) !== self::DIMENSIONS) {
            throw new InvalidEmbeddingPayload('dim is not ' . self::DIMENSIONS);
        }

        $encoded = $result['vector'] ?? null;
        $bytes = is_string($encoded) ? base64_decode($encoded, true) : false;

        if ($bytes === false) {
            throw new InvalidEmbeddingPayload('vector is not base64');
        }

        $vector = HalfFloat::unpackLittleEndian($bytes);

        if ($vector === null || count($vector) !== self::DIMENSIONS) {
            throw new InvalidEmbeddingPayload(sprintf('vector holds %d bytes, not %d', strlen($bytes), self::DIMENSIONS * 2));
        }

        $allZero = true;

        foreach ($vector as $value) {
            if (!is_finite($value)) {
                throw new InvalidEmbeddingPayload('vector holds NaN or infinity');
            }

            $allZero = $allZero && $value === 0.0;
        }

        if ($allZero) {
            throw new InvalidEmbeddingPayload('vector is all zeros');
        }

        return new self($vector);
    }
}
