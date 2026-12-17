<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\EventWizard;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\FormData\EventWizardDatesFormData;
use SpeedPuzzling\Web\Results\EventWizardSeriesEdition;
use SpeedPuzzling\Web\Results\EventWizardSeriesRound;
use SpeedPuzzling\Web\Services\EventWizard\EventWizardDatesPrefill;
use SpeedPuzzling\Web\Value\RoundCategory;

final class EventWizardDatesPrefillTest extends TestCase
{
    public function testTheRoundsAreThoseOfTheLatestDateThatHasAny(): void
    {
        $data = new EventWizardDatesFormData();
        // The last date still waits for its rounds - the next ones do not start empty for that
        $like = EventWizardDatesPrefill::apply($data, [self::date('2027-01-07', '18:00'), self::date('2027-01-14', '19:00'), self::date('2027-01-21', null)]);

        self::assertSame('2027-01-14', $like?->format('Y-m-d'));
        self::assertTrue($data->withRounds);
        self::assertSame([RoundCategory::Duo, '19:00', 90], [$data->category, $data->startTime, $data->minutesLimit]);
        self::assertSame(['2027-01-22', 4], [$data->starting?->format('Y-m-d'), $data->weekday]);
    }

    public function testADateKnownByItsRoundAloneCounts(): void
    {
        $data = new EventWizardDatesFormData();
        $like = EventWizardDatesPrefill::apply($data, [self::date('2027-01-07', '19:00', dated: false), self::date('2027-01-14', '19:00', dated: false)]);

        self::assertSame('2027-01-14', $like?->format('Y-m-d'));
        self::assertTrue($data->withRounds);
        self::assertSame('2027-01-15', $data->starting?->format('Y-m-d'));
    }

    public function testDatesWithoutAnyRoundStayWithoutRounds(): void
    {
        $data = new EventWizardDatesFormData();

        self::assertNull(EventWizardDatesPrefill::apply($data, [self::date('2027-01-07', null), self::date('2027-01-14', null)]));
        self::assertFalse($data->withRounds);
    }

    private static function date(string $day, null|string $startTime, bool $dated = true): EventWizardSeriesEdition
    {
        $rounds = $startTime === null ? [] : [new EventWizardSeriesRound(
            id: 'round-' . $day,
            name: 'Pairs',
            startsAt: (new DateTimeImmutable($day . ' ' . $startTime, new DateTimeZone('America/New_York')))->setTimezone(new DateTimeZone('UTC')),
            timezone: 'America/New_York',
            category: RoundCategory::Duo,
            teamSize: null,
            minutesLimit: 90,
            startTimeKnown: true,
        )];

        return new EventWizardSeriesEdition(
            competitionId: 'date-' . $day,
            name: 'Night Cup ' . $day,
            isDraft: false,
            dateFrom: $dated ? new DateTimeImmutable($day, new DateTimeZone('UTC')) : null,
            roundsCount: count($rounds),
            puzzlesCount: 3,
            rounds: $rounds,
        );
    }
}
