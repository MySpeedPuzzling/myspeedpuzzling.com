<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\HalfFloat;

final class HalfFloatTest extends TestCase
{
    #[DataProvider('knownPatterns')]
    public function testKnownBitPatterns(int $bits, float $expected): void
    {
        self::assertSame($expected, HalfFloat::toFloat($bits));
    }

    /**
     * @return iterable<string, array{int, float}>
     */
    public static function knownPatterns(): iterable
    {
        yield 'zero' => [0x0000, 0.0];
        yield 'one' => [0x3C00, 1.0];
        yield 'minus two' => [0xC000, -2.0];
        yield 'one half' => [0x3800, 0.5];
        yield 'one third, rounded' => [0x3555, 0.333251953125];
        yield 'smallest above one' => [0x3C01, 1.0009765625];
        yield 'largest normal' => [0x7BFF, 65504.0];
        yield 'smallest normal' => [0x0400, 6.103515625E-5];
        yield 'smallest subnormal' => [0x0001, 5.9604644775390625E-8];
        yield 'largest subnormal' => [0x03FF, 6.097555160522461E-5];
        yield 'negative subnormal' => [0x8001, -5.9604644775390625E-8];
        yield 'infinity' => [0x7C00, INF];
        yield 'minus infinity' => [0xFC00, -INF];
    }

    public function testNegativeZeroKeepsItsSign(): void
    {
        $value = HalfFloat::toFloat(0x8000);

        self::assertSame(0.0, $value);
        self::assertSame(-INF, fdiv(1.0, $value));
    }

    public function testNaN(): void
    {
        self::assertNan(HalfFloat::toFloat(0x7E00));
        self::assertNan(HalfFloat::toFloat(0xFC01));
    }

    public function testUnpacksLittleEndian(): void
    {
        self::assertSame([1.0, -2.0, 0.5], HalfFloat::unpackLittleEndian("\x00\x3C\x00\xC0\x00\x38"));
    }

    public function testRefusesAnOddByteCount(): void
    {
        self::assertNull(HalfFloat::unpackLittleEndian("\x00\x3C\x00"));
        self::assertNull(HalfFloat::unpackLittleEndian(''));
    }
}
