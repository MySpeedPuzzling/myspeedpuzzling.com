<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * IEEE-754 half precision (binary16) to PHP floats - the pipeline's embeddings are base64 of little-endian f16 values
 * (docs/features/insights/image-taxonomy.md §11) and PHP's unpack() has no f16 format. Every half float is exactly
 * representable as a double, so the conversion is lossless.
 */
final class HalfFloat
{
    /**
     * One binary16 value (its 16 bits as an int): 1 sign bit, 5 exponent bits (bias 15), 10 mantissa bits.
     */
    public static function toFloat(int $bits): float
    {
        $sign = ($bits & 0x8000) !== 0 ? -1.0 : 1.0;
        $exponent = ($bits >> 10) & 0x1F;
        $mantissa = $bits & 0x3FF;

        if ($exponent === 0) {
            // Zero (signed) and the subnormals: 0.mantissa × 2^-14
            return $sign * $mantissa * 2 ** -24;
        }

        if ($exponent === 0x1F) {
            return $mantissa === 0 ? $sign * INF : NAN;
        }

        return $sign * (1 + $mantissa / 1024) * 2 ** ($exponent - 15);
    }

    /**
     * Little-endian binary16 values, packed - null when the byte count is odd.
     *
     * @return null|list<float>
     */
    public static function unpackLittleEndian(string $bytes): null|array
    {
        if ($bytes === '' || strlen($bytes) % 2 !== 0) {
            return null;
        }

        $words = unpack('v*', $bytes);

        if ($words === false) {
            return null;
        }

        $floats = [];

        foreach ($words as $word) {
            assert(is_int($word));
            $floats[] = self::toFloat($word);
        }

        return $floats;
    }
}
