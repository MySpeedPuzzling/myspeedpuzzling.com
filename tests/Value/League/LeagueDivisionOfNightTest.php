<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value\League;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\League\LeagueDivisionOfNight;

final class LeagueDivisionOfNightTest extends TestCase
{
    /**
     * @param array<string, string> $divisions
     */
    #[DataProvider('names')]
    public function testTheDivisionNamedInTheNight(string $night, array $divisions, null|string $expected): void
    {
        self::assertSame($expected, LeagueDivisionOfNight::of($night, $divisions));
    }

    /**
     * @return iterable<string, array{string, array<string, string>, null|string}>
     */
    public static function names(): iterable
    {
        $two = ['c' => 'Competitive', 'r' => 'Relaxed'];

        yield 'named' => ['Week 1 · Relaxed', $two, 'r'];
        yield 'any case' => ['RELAXED evening', $two, 'r'];
        yield 'none named' => ['Spring evening 1', $two, null];
        yield 'only whole words' => ['Unrelaxed evening', $two, null];
        yield 'a number is a word' => ['Division 10', ['a' => 'Division 1', 'b' => 'Division 10'], 'b'];
        yield 'the longest wins' => ['Week 2 - Relaxed Plus', ['r' => 'Relaxed', 'p' => 'Relaxed Plus'], 'p'];
        yield 'accents and signs' => ['Večer (začátečníci)', ['a' => 'Pokročilí', 'b' => 'Začátečníci'], 'b'];
        yield 'one division' => ['Spring evening 1', ['c' => 'Competitive'], 'c'];
        yield 'no divisions' => ['Week 1 · Relaxed', [], null];
    }
}
