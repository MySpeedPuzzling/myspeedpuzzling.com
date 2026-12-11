<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use SpeedPuzzling\Web\Value\Siglip2Embedding;

/**
 * `embed_siglip2` / `embed_siglip2_full` analysis results as the pipeline pushes them (image-taxonomy.md §11), built
 * from a few leading values (the rest zeros) - only values with a known binary16 pattern, so tests can compare exactly.
 */
final class Siglip2Payloads
{
    private const array HALF_BITS = [
        '1' => 0x3C00,
        '0.5' => 0x3800,
        '0.25' => 0x3400,
        '-1' => 0xBC00,
        '0' => 0x0000,
    ];

    /**
     * @param list<float> $leading
     *
     * @return array<string, mixed>
     */
    public static function result(array $leading, int $dim = Siglip2Embedding::DIMENSIONS): array
    {
        return [
            'dim' => $dim,
            'dtype' => 'f16',
            'norm' => 'l2',
            'model' => 'google/siglip2-so400m-patch14-384',
            'schema' => 1,
            'vector' => base64_encode(self::pack($leading, $dim)),
        ];
    }

    /**
     * @param list<float> $leading
     *
     * @return list<float> the vector result() encodes, as the decoder must read it
     */
    public static function vector(array $leading, int $dim = Siglip2Embedding::DIMENSIONS): array
    {
        return array_merge(array_map(floatval(...), $leading), array_fill(0, $dim - count($leading), 0.0));
    }

    /**
     * @param list<float> $leading
     */
    public static function pack(array $leading, int $dim): string
    {
        $bits = [];

        foreach ($leading as $value) {
            $key = (string) $value;
            assert(isset(self::HALF_BITS[$key]), "no known half-float pattern for {$key}");
            $bits[] = self::HALF_BITS[$key];
        }

        return pack('v*', ...array_merge($bits, array_fill(0, $dim - count($bits), 0)));
    }
}
