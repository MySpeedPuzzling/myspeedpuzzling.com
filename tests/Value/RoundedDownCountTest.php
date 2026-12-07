<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\RoundedDownCount;

final class RoundedDownCountTest extends TestCase
{
    /**
     * @return iterable<string, array{int, int}>
     */
    public static function counts(): iterable
    {
        yield 'small stays' => [94, 94];
        yield 'nothing' => [0, 0];
        yield 'thousands' => [1271, 1000];
        yield 'puzzlers' => [12888, 12500];
        yield 'catalogue' => [49364, 49000];
        yield 'fifty thousand by itself' => [50012, 50000];
        yield 'solve times' => [625048, 625000];
        yield 'millions' => [1234567, 1234500];
        yield 'exact' => [12000, 12000];
    }

    #[DataProvider('counts')]
    public function testAFloorToTheNearestFiveHundred(int $count, int $expected): void
    {
        self::assertSame($expected, RoundedDownCount::of($count));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function locales(): iterable
    {
        yield 'en' => ['en', '12,500'];
        yield 'ja' => ['ja', '12,500'];
        yield 'de' => ['de', '12.500'];
        yield 'es' => ['es', '12.500'];
        yield 'cs' => ['cs', "12\u{a0}500"];
        yield 'fr' => ['fr', "12\u{202f}500"];
    }

    #[DataProvider('locales')]
    public function testWrittenWithTheLocalesThousandsSeparator(string $locale, string $expected): void
    {
        self::assertSame($expected, RoundedDownCount::format(12888, $locale));
    }

    public function testAnExactCountInTheSameWriting(): void
    {
        self::assertSame('1,271', RoundedDownCount::inLocale(1271, 'en'));
        self::assertSame('1.271', RoundedDownCount::inLocale(1271, 'de'));
        self::assertSame('640', RoundedDownCount::inLocale(640, 'en'));
    }
}
