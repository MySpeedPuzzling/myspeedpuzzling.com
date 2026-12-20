<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\Ranking;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\League\Ranking\RankingSourceLine;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingDoubles;

/**
 * Which events are one event before anybody answers, and which are only asked about (ranking.md "One event from two
 * sources"): a person must never lose a result because two names merely look alike.
 */
final class RankingDoublesTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, string, null|bool}>
     */
    public static function provideEvents(): iterable
    {
        // list name, its day, published name, its day => null = not asked, false = both count and asked, true = counts once
        yield 'the same name, the same day' => ['Spring Cup', '2026-03-07', 'Spring Cup', '2026-03-07', true];
        yield 'the same words in another order, the year left out' => ['Spring Cup 2026', '2026-03-07', 'Cup, Spring', '2026-03-07', true];
        yield 'the same name a day apart' => ['Spring Cup', '2026-03-07', 'Spring Cup', '2026-03-08', false];
        yield 'one name inside the other' => ['Spring Open', '2026-03-07', 'Spring Open Riverbend', '2026-03-07', false];
        yield 'a final is another event' => ['Spring Open', '2026-03-07', 'Spring Open Final', '2026-03-08', null];
        yield 'a semifinal is another event' => ['Spring Open', '2026-03-07', 'Spring Open Semifinal', '2026-03-07', null];
        yield 'a number only one of them has' => ['Spring Open', '2026-03-07', 'Spring Open 2', '2026-03-07', null];
        yield 'another number' => ['Monthly 3', '2026-03-07', 'Monthly 4', '2026-03-07', null];
    }

    #[DataProvider('provideEvents')]
    public function testOnlyTheSameNameOnTheSameDayCountsOnceWithoutAnAnswer(string $listName, string $listDay, string $name, string $day, null|bool $once): void
    {
        $lines = [
            'list' => new RankingSourceLine('robin', 'i:' . $listName . $listDay, $listName, $listDay, 'list-1', 'list-1'),
            'round' => new RankingSourceLine('robin', 'c:cup', $name, $day),
        ];

        $found = RankingDoubles::of($lines, []);

        if ($once === null) {
            self::assertSame([], $found->pairs);
            self::assertSame([], $found->doubles);

            return;
        }

        self::assertCount(1, $found->pairs);
        self::assertSame($once, array_values($found->pairs)[0]->alike);
        // Both count until the organiser says otherwise - nothing is ranked out of the person's results
        self::assertSame($once, $found->doubles !== []);
    }
}
