<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\SeriesEditions;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Services\SeriesEditions\DayInName;
use Symfony\Component\Translation\IdentityTranslator;

final class DayInNameTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideNames(): iterable
    {
        yield 'English' => ['Puzzle Night 4 February 2027', 'Puzzle Night 11 February 2027'];
        yield 'Czech' => ['Puzzle večer 4. února 2027', 'Puzzle večer 11. února 2027'];
        yield 'German' => ['Puzzle-Abend 4. Februar 2027', 'Puzzle-Abend 11. Februar 2027'];
        yield 'Japanese' => ['パズルナイト 2027年2月4日', 'パズルナイト 2027年2月11日'];
        yield 'another day' => ['Puzzle Night 14 February 2027', 'Puzzle Night 14 February 2027'];
        yield 'the day in the middle' => ['4 February 2027 Puzzle Night', '4 February 2027 Puzzle Night'];
        yield 'nothing but the day' => ['4 February 2027', '4 February 2027'];
        yield 'written another way' => ['Puzzle Night 4.2.2027', 'Puzzle Night 4.2.2027'];
    }

    #[DataProvider('provideNames')]
    public function testOnlyANameThatEndsWithExactlyItsDayFollows(string $name, string $expected): void
    {
        $dayInName = new DayInName(new EventsPageDates(new IdentityTranslator()));

        self::assertSame($expected, $dayInName->moved($name, new DateTimeImmutable('2027-02-04'), new DateTimeImmutable('2027-02-11')));
    }
}
