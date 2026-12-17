<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\Ranking;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\League\Ranking\RankingImportRow;
use SpeedPuzzling\Web\Services\Leagues\Ranking\RankingImportReader;
use SpeedPuzzling\Web\Value\League\Ranking\RankingImportField;
use SpeedPuzzling\Web\Value\League\Ranking\RankingReading;
use SpeedPuzzling\Web\Value\ParticipantSheet;

final class RankingImportReaderTest extends TestCase
{
    private const array HEADERS = ['Name', 'Event', 'Date', 'Points', 'Place', 'Participants', 'Events', 'Country', 'Code', 'Note'];

    #[DataProvider('provideHeadings')]
    public function testColumnsAreKnownByTheirHeadings(string $headings, string $expected): void
    {
        $columns = RankingImportReader::columns(explode('|', $headings));
        asort($columns);

        self::assertSame($expected, implode(' ', array_map(static fn (string $field, int $column): string => $field . $column, array_keys($columns), $columns)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideHeadings(): iterable
    {
        yield 'English' => ['Full name|Event|Date|Pts.|Place|Out of|MySpeedPuzzling code', 'name0 event1 day2 points3 place4 field5 code6'];
        yield 'headings of people who wrote it for themselves' => ['Name|Event|When|Pts|MSP ID|Remarks', 'name0 event1 day2 points3 code4 note5'];
        yield 'Czech' => ['Jméno|Soutěž|Datum|Body|Umístění|Počet účastníků|Země|Poznámka', 'name0 event1 day2 points3 place4 field5 country6 note7'];
        yield 'German' => ['Punkte|Platz|Name|Veranstaltung|Tag', 'points0 place1 name2 event3 day4'];
        yield 'Spanish' => ['Nombre|Evento|Fecha|Puntos|Puesto', 'name0 event1 day2 points3 place4'];
        yield 'French' => ['Nom|Événement|Date|Points|Place', 'name0 event1 day2 points3 place4'];
        yield 'Japanese' => ['名前|大会|日付|ポイント|順位', 'name0 event1 day2 points3 place4'];
        yield 'nothing known' => ['A|B', ''];
    }

    #[DataProvider('provideDays')]
    public function testDaysAreReadAsPeopleWriteThem(string $written, null|string $expected, bool $dayFirst = true): void
    {
        $row = $this->read([['Robin Vale', 'Spring', $written, '5']], $dayFirst)[0];

        self::assertSame($expected, $row->line?->day);
        self::assertSame($expected === null ? [RankingImportField::Day->value => $written] : [], $row->problems);
    }

    /**
     * @return iterable<string, array{0: string, 1: null|string, 2?: bool}>
     */
    public static function provideDays(): iterable
    {
        yield 'ISO' => ['2026-03-07', '2026-03-07'];
        yield 'ISO with a time' => ['2026-03-07 00:00:00', '2026-03-07'];
        yield 'dots' => ['7.3.2026', '2026-03-07'];
        yield 'dots with spaces, the month first elsewhere' => ['7. 3. 2026', '2026-03-07', false];
        yield 'slashes, the day first' => ['07/03/2026', '2026-03-07'];
        yield 'slashes, the month first' => ['07/03/2026', '2026-07-03', false];
        yield 'two digits of the year' => ['07/03/26', '2026-03-07'];
        yield 'in words' => ['7 March 2026', '2026-03-07'];
        yield 'in words, the American way' => ['Mar 7, 2026', '2026-03-07'];
        yield 'Japanese' => ['2026年3月7日', '2026-03-07'];
        yield "Excel's own number" => ['46088', '2026-03-07'];
        yield 'a leap day' => ['29.2.2024', '2024-02-29'];
        yield 'no such day' => ['30.2.2026', null];
        yield 'a year alone' => ['2026', null];
        yield 'still to come' => ['2026-10-16', null];
        yield 'nothing' => ['', null];
    }

    #[DataProvider('providePoints')]
    public function testPointsWithACommaOrAPoint(string $written, null|int $hundredths): void
    {
        self::assertSame($hundredths, $this->read([['Robin Vale', 'Spring', '2026-03-07', $written]])[0]->line?->points);
    }

    /**
     * @return iterable<string, array{string, null|int}>
     */
    public static function providePoints(): iterable
    {
        yield 'whole' => ['25', 2500];
        yield 'a comma' => ['69,5', 6950];
        yield 'a point' => ['87.25', 8725];
        yield 'thousands' => ['1,234.5', 123450];
        yield 'thousands the other way' => ['1.234,5', 123450];
        yield 'with a word' => ['25 pts', 2500];
        yield 'nought' => ['0', 0];
        yield 'below nought' => ['-5', null];
        yield 'no number' => ['first', null];
        yield 'too many' => ['99999999', null];
    }

    /**
     * @param list<string> $points
     */
    #[DataProvider('provideSeparators')]
    public function testOneSeparatorWithThreeDigitsIsAskedAboutOnce(array $points, null|string $expected): void
    {
        self::assertSame($expected, RankingImportReader::separator(new ParticipantSheet(['Points'], array_map(static fn (string $value): array => [$value], $points)), ['points' => 0]));
    }

    /**
     * @return iterable<string, array{list<string>, null|string}>
     */
    public static function provideSeparators(): iterable
    {
        yield 'nobody can tell' => [['1,234', '980', '45'], null];
        yield 'a point too' => [['1.234', '980'], null];
        yield 'another one with a comma before one digit' => [['1,234', '98,5'], RankingReading::DECIMALS];
        yield 'both separators somewhere' => [['1,234', '98.5'], RankingReading::THOUSANDS];
        yield 'both in one number' => [['1,234', '2,345.5'], RankingReading::THOUSANDS];
        yield 'nothing to ask' => [['980', '45,5', '0,125'], RankingReading::THOUSANDS];
    }

    public function testTheAnswerHoldsForTheWholeFile(): void
    {
        $points = fn (string $separator): array => array_map(static fn (RankingImportRow $row): null|int => $row->line?->points, $this->read([['Robin Vale', 'Spring', '2026-03-07', '1,234'], ['Kim Marsh', 'Spring', '2026-03-07', '12.500'], ['Zoe Field', 'Spring', '2026-03-07', '45']], separator: $separator));

        self::assertSame([123400, 1250000, 4500], $points(RankingReading::THOUSANDS));
        self::assertSame([123, 1250, 4500], $points(RankingReading::DECIMALS));
    }

    public function testTheSurnameInFrontIsTurnedAround(): void
    {
        $names = fn (string $name, bool $surnameFirst = false): null|string => $this->read([[$name, 'Spring', '2026-03-07', '5']], surnameFirst: $surnameFirst)[0]->line?->name;

        self::assertSame('Robin Vale', $names('Vale, Robin'));
        self::assertSame('Robin de la Vale', $names('de la Vale, Robin'));
        self::assertSame('Vale Robin', $names('Vale Robin'));
        self::assertSame('Robin Vale', $names('Vale Robin', surnameFirst: true));
        self::assertSame('Robin', $names('Robin', surnameFirst: true));
    }

    public function testWhatTheLineStillSaysAndWhatItCannot(): void
    {
        [$whole, $together, $wrong, $noName] = $this->read([
            [' Robin  Vale ', 'Spring', '2026-03-07', '25', '2', '80', '6', 'CZ', '#abc12', 'A long  road'],
            ['Kim Marsh', 'Spring', '2026-03-07', '20', '3rd of 80', '', '', 'Germany', '', ''],
            ['Zoe Field', 'Spring', '2026-03-07', '20', 'winner', 'many', '1000', 'Atlantis', '', ''],
            ['', '', '2026-03-07', 'x'],
        ]);

        self::assertNotNull($whole->line);
        self::assertSame(['Robin Vale', 2, 80, 6, 'cz', 'ABC12', 'A long road'], [$whole->line->name, $whole->line->place, $whole->line->fieldSize, $whole->line->events, $whole->line->country, $whole->line->code, $whole->line->note]);
        self::assertSame([3, 80, 1, 'de', null], [$together->line?->place, $together->line?->fieldSize, $together->line?->events, $together->line?->country, $together->line?->note]);
        // Left out and told about, the points count
        self::assertNotNull($wrong->line);
        self::assertNull($wrong->line->place);
        self::assertSame(['place' => 'winner', 'field' => 'many', 'events' => '1000', 'country' => 'Atlantis'], $wrong->ignored);
        self::assertNull($noName->line);
        self::assertSame(['name' => '', 'event' => '', 'points' => 'x'], $noName->problems);
    }

    public function testOneNameTwiceInOneEventIsCountedTwice(): void
    {
        $rows = $this->read([['Anna Kowal', 'Spring', '2026-03-07', '5'], ['anna kowal', 'Spring', '2026-03-07', '3'], ['Anna Kowal', 'Autumn', '2025-10-04', '3']]);

        self::assertSame([1, 2, 1], array_map(static fn (RankingImportRow $row): null|int => $row->line?->occurrence, $rows));
        self::assertNotSame($rows[0]->line?->scope(), $rows[1]->line?->scope());
    }

    public function testTheFileTellsWhetherTheDayGoesFirst(): void
    {
        $days = static fn (string ...$days): ParticipantSheet => new ParticipantSheet(['Day'], array_values(array_map(static fn (string $day): array => [$day], $days)));

        self::assertTrue(RankingImportReader::dayFirst($days('03/07/2026', '25/07/2026'), ['day' => 0]));
        self::assertFalse(RankingImportReader::dayFirst($days('03/07/2026', '07/25/2026'), ['day' => 0]));
        self::assertNull(RankingImportReader::dayFirst($days('03/07/2026'), ['day' => 0]));
        self::assertTrue(RankingImportReader::dayFirst($days('05/05/2026', '2026-03-07'), ['day' => 0]), 'nothing to ask');
    }

    /**
     * @param list<list<string>> $rows
     *
     * @return list<RankingImportRow>
     */
    private function read(array $rows, bool $dayFirst = true, null|string $separator = null, bool $surnameFirst = false): array
    {
        $numbered = [];

        foreach ($rows as $index => $cells) {
            $numbered[$index + 2] = array_pad($cells, count(self::HEADERS), '');
        }

        return RankingImportReader::read(new ParticipantSheet(self::HEADERS, $numbered), RankingImportReader::columns(self::HEADERS), new RankingReading($dayFirst, RankingReading::separator($separator), $surnameFirst), new DateTimeImmutable('2026-10-14 12:00:00'));
    }
}
