<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\Leagues\LeagueNightName;

final class LeagueNightNameTest extends TestCase
{
    /**
     * @param list<string> $shownBeside
     */
    #[DataProvider('names')]
    public function testOnlyWhatThePageDoesNotSayAnyway(string $name, array $shownBeside, string $expected): void
    {
        // A Monday
        self::assertSame($expected, LeagueNightName::beyond($name, new DateTimeImmutable('2026-10-05 UTC'), $shownBeside));
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function names(): iterable
    {
        $beside = ['Frostford League', 'Old Mill Taproom', 'Competitive', 'Relaxed'];

        yield 'week, weekday, division and place' => ['Week 1 - Monday - Competitive - Old Mill Taproom', $beside, ''];
        yield 'a date in front' => ['10/5/26 Week 1 · Relaxed', $beside, ''];
        yield 'German' => ['Woche 1 – Montag – Relaxed', $beside, ''];
        yield 'Japanese' => ['第1週 · 月曜日', $beside, ''];
        yield 'its own name stays as written' => ['Friendly evening: the library', $beside, 'Friendly evening: the library'];
        yield 'only the part of its own' => ['Week 6 - Grand finale - Old Mill Taproom', $beside, 'Grand finale'];
        yield 'another weekday than the one played on' => ['Week 1 - Tuesday', $beside, 'Tuesday'];
        yield 'a number that is no week' => ['Group 3', $beside, 'Group 3'];
        yield 'a division named inside a longer word' => ['Relaxedish', $beside, 'Relaxedish'];
    }
}
