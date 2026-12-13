<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value\EventWizard;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\EventWizard\DateRoundRow;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * One round row of the series' "Dates and rounds" (creation-wizard.md "Each date's rounds"): what the page posts, read
 * and checked field by field
 */
final class DateRoundRowTest extends TestCase
{
    /**
     * @return iterable<string, array{mixed, list<string>}>
     */
    public static function rows(): iterable
    {
        yield 'a solo round' => [['category' => 'solo', 'startTime' => '11:00', 'minutesLimit' => '60'], []];
        yield 'a native time field with seconds' => [['category' => 'duo', 'startTime' => '14:00:00', 'minutesLimit' => '90'], []];
        yield 'one-digit hour' => [['category' => 'solo', 'startTime' => '9:05', 'minutesLimit' => '45'], []];
        yield 'a team without a size' => [['category' => 'team', 'startTime' => '15:00', 'minutesLimit' => '120', 'teamSize' => ''], []];
        yield 'a team of 21' => [['category' => 'team', 'startTime' => '15:00', 'minutesLimit' => '120', 'teamSize' => '21'], [DateRoundRow::FIELD_TEAM_SIZE]];
        yield 'a pairs round ignores a team size' => [['category' => 'duo', 'startTime' => '15:00', 'minutesLimit' => '120', 'teamSize' => '99'], []];
        yield 'no such time' => [['category' => 'solo', 'startTime' => '25:00', 'minutesLimit' => '60'], [DateRoundRow::FIELD_START_TIME]];
        yield 'no limit' => [['category' => 'solo', 'startTime' => '11:00', 'minutesLimit' => ''], [DateRoundRow::FIELD_MINUTES_LIMIT]];
        yield 'a zero limit' => [['category' => 'solo', 'startTime' => '11:00', 'minutesLimit' => '0'], [DateRoundRow::FIELD_MINUTES_LIMIT]];
        yield 'an unknown kind' => [['category' => 'quartet', 'startTime' => '11:00', 'minutesLimit' => '60'], [DateRoundRow::FIELD_CATEGORY]];
        yield 'not a row at all' => ['nonsense', [DateRoundRow::FIELD_CATEGORY, DateRoundRow::FIELD_START_TIME, DateRoundRow::FIELD_MINUTES_LIMIT]];
        yield 'arrays instead of strings' => [['category' => ['solo'], 'startTime' => ['11:00'], 'minutesLimit' => 60], [DateRoundRow::FIELD_CATEGORY, DateRoundRow::FIELD_START_TIME, DateRoundRow::FIELD_MINUTES_LIMIT]];
    }

    /**
     * @param list<string> $invalid
     */
    #[DataProvider('rows')]
    public function testItIsReadAndChecked(mixed $posted, array $invalid): void
    {
        self::assertSame($invalid, DateRoundRow::fromPosted($posted)->invalidFields());
    }

    public function testTheValuesOfAValidRow(): void
    {
        $team = DateRoundRow::fromPosted(['category' => 'team', 'startTime' => ' 9:30:00 ', 'minutesLimit' => '120', 'teamSize' => '4']);
        self::assertSame(RoundCategory::Team, $team->roundCategory());
        self::assertSame('09:30', $team->normalizedStartTime());
        self::assertSame(120, $team->minutes());
        self::assertSame(4, $team->size());

        // Pairs have no team size
        self::assertNull(DateRoundRow::fromPosted(['category' => 'duo', 'startTime' => '14:00', 'minutesLimit' => '90', 'teamSize' => '4'])->size());
    }

    public function testRowsAreSortedByTheirStartAndATemplateRowIsNormalized(): void
    {
        $rows = DateRoundRow::sorted([
            DateRoundRow::of(RoundCategory::Duo, '14:00', 90, null),
            DateRoundRow::fromPosted(['category' => 'solo', 'startTime' => 'later', 'minutesLimit' => '60']),
            DateRoundRow::of(RoundCategory::Solo, '9:00', 60, null),
        ]);

        self::assertSame(['09:00', '14:00', 'later'], array_map(static fn (DateRoundRow $row): string => $row->startTime, $rows));
        self::assertSame('', DateRoundRow::of(RoundCategory::Solo, null, null, null)->minutesLimit);
    }
}
