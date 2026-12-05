<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Organizations;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\EventOccurrence;
use SpeedPuzzling\Web\Results\OrganizationDirectoryRow;
use SpeedPuzzling\Web\Results\OrganizationRef;
use SpeedPuzzling\Web\Results\Organizations\OrganizationsDirectoryItem;
use SpeedPuzzling\Web\Services\Organizations\OrganizationsDirectoryBuilder;
use SpeedPuzzling\Web\Tests\Services\EventDetail\PathUrlGenerator;

/**
 * The organizations directory's order (docs/features/organizations/README.md "Directory"): something coming (live,
 * next, ongoing) by that date, then only past events by the most recent one (newest first), then nothing - each by
 * name after that. Made-up names.
 */
final class OrganizationsDirectoryBuilderTest extends TestCase
{
    private const string NOW = '2026-10-15 10:00';

    public function testSomethingComingFirstThenTheMostRecentPastThenByName(): void
    {
        $organizations = [
            self::row('a', 'Aspen Club'),
            self::row('b', 'Birch Puzzlers'),
            self::row('c', 'Cedar Guild'),
            self::row('d', 'Dune Society'),
            self::row('e', 'Elm Circle'),
            self::row('f', 'Fir Collective'),
        ];

        $occurrences = [
            // Aspen: last one a year ago
            self::occurrence('a', '2025-10-01'),
            // Birch: next in a month (and one past)
            self::occurrence('b', '2026-11-15'),
            self::occurrence('b', '2026-01-01'),
            // Cedar: nothing
            // Dune: last one last month
            self::occurrence('d', '2026-09-01'),
            // Elm: next in a week
            self::occurrence('e', '2026-10-22'),
            // Fir: nothing either
        ];

        $directory = new OrganizationsDirectoryBuilder(new PathUrlGenerator())
            ->build($organizations, $occurrences, new DateTimeImmutable(self::NOW, new DateTimeZone('UTC')), 'en');

        self::assertSame(
            [['Elm Circle', 'next'], ['Birch Puzzlers', 'next'], ['Dune Society', 'last'], ['Aspen Club', 'last'], ['Cedar Guild', 'none'], ['Fir Collective', 'none']],
            array_map(static fn (OrganizationsDirectoryItem $item): array => [$item->name, $item->next->type], $directory->items),
        );
    }

    private static function row(string $id, string $name): OrganizationDirectoryRow
    {
        return new OrganizationDirectoryRow(
            id: $id,
            name: $name,
            shortName: null,
            slug: strtolower(str_replace(' ', '-', $name)),
            logo: null,
            kind: null,
            countryCode: null,
            region: null,
            seriesCount: 0,
            eventCount: 1,
        );
    }

    private static function occurrence(string $organizationId, string $day): EventOccurrence
    {
        static $number = 0;
        $number++;

        return new EventOccurrence(
            competitionId: sprintf('018d0099-0000-7000-9000-%012d', $number),
            name: 'Event ' . $number,
            slug: 'event-' . $number,
            organization: new OrganizationRef($organizationId, $organizationId, null, $organizationId, true),
            startDate: new DateTimeImmutable($day, new DateTimeZone('UTC')),
        );
    }
}
