<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Services\EventsPage\EventsIndexFactory;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Tests\Services\EventsPage\EventsIndexExamples;
use SpeedPuzzling\Web\Twig\EventsSearchTwigExtension;
use SpeedPuzzling\Web\Value\CountryCode;
use SpeedPuzzling\Web\Value\SearchText;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The events page filters and searches in the browser over the index the server renders
 * (assets/events_index.js, docs/features/events-page/implementation-plan.md 1.7). Runs the real module under node.
 */
final class EventsIndexScriptTest extends KernelTestCase
{
    public function testScopeMatching(): void
    {
        $results = $this->runInNode(['scopes' => [
            ['scopeKey' => 'cz', 'scope' => 'all'],
            ['scopeKey' => 'online', 'scope' => 'all'],
            ['scopeKey' => 'cz', 'scope' => 'cz'],
            ['scopeKey' => 'online', 'scope' => 'online'],
            // An online series with a country is not in that country's view
            ['scopeKey' => 'online', 'scope' => 'ca'],
            ['scopeKey' => 'de', 'scope' => 'cz'],
            ['scopeKey' => '', 'scope' => 'cz'],
            ['scopeKey' => 'cz', 'scope' => 'online'],
        ]])['scopes'];

        self::assertSame([true, true, true, true, false, false, false, false], $results);
    }

    public function testEveryTypedWordMustMatchAndAbbreviationsFindTheirNames(): void
    {
        $entry = ['x' => SearchText::fold('World Jigsaw Puzzle Championship 2026 Valencia Spain España 2026')];
        $online = ['x' => SearchText::fold('Session 3 Harbor Jigsaw Nights online Kanada Canada 2026')];

        $queries = [
            ['query' => '', 'entry' => $entry],
            ['query' => 'valencia', 'entry' => $entry],
            ['query' => 'WJPC 2026', 'entry' => $entry],
            ['query' => 'wjpc spain', 'entry' => $entry],
            ['query' => 'españa', 'entry' => $entry],
            ['query' => 'valencia 2025', 'entry' => $entry],
            ['query' => 'ejpc', 'entry' => $entry],
            ['query' => 'harbor online', 'entry' => $online],
            ['query' => 'harbor prague', 'entry' => $online],
        ];

        self::assertSame(
            [true, true, true, true, true, false, false, true, false],
            $this->runInNode(['queries' => $queries])['queries'],
        );
    }

    /**
     * The server folds the index (SearchText::fold()), the browser only what is typed - accents and letters like ø, ß
     * must meet in the middle
     */
    public function testAPhpFoldedEntryIsFoundByATypedQueryWithAccents(): void
    {
        $entry = ['x' => SearchText::fold('Ærø Straße Puzzle Cup Søby Dánsko Denmark 2025')];

        self::assertSame([true, true, true, true, false], $this->runInNode(['queries' => [
            ['query' => 'Ærø', 'entry' => $entry],
            ['query' => 'straße', 'entry' => $entry],
            ['query' => 'SØBY dánsko', 'entry' => $entry],
            ['query' => 'aero strasse', 'entry' => $entry],
            ['query' => 'sobyx', 'entry' => $entry],
        ]])['queries']);
    }

    public function testDaysAndMonthsIncludingLongRunningEntries(): void
    {
        $oneDay = ['f' => '2026-11-05', 't' => null];
        $weekend = ['f' => '2026-10-31', 't' => '2026-11-01'];
        $longRunning = ['f' => '2026-09-01', 't' => '2027-02-01', 'lr' => true];
        $series = ['f' => null, 't' => null];

        $results = $this->runInNode([
            'days' => [
                ['entry' => $oneDay, 'day' => '2026-11-05'],
                ['entry' => $oneDay, 'day' => '2026-11-06'],
                ['entry' => $weekend, 'day' => '2026-11-01'],
                ['entry' => $longRunning, 'day' => '2026-12-24'],
                ['entry' => $longRunning, 'day' => '2027-02-02'],
                ['entry' => $series, 'day' => '2026-11-05'],
            ],
            'months' => [
                ['entry' => $oneDay, 'year' => 2026, 'month0' => 10],
                ['entry' => $oneDay, 'year' => 2026, 'month0' => 9],
                ['entry' => $weekend, 'year' => 2026, 'month0' => 9],
                ['entry' => $weekend, 'year' => 2026, 'month0' => 10],
                ['entry' => $longRunning, 'year' => 2027, 'month0' => 0],
                ['entry' => $longRunning, 'year' => 2027, 'month0' => 2],
                ['entry' => $series, 'year' => 2026, 'month0' => 10],
            ],
        ]);

        self::assertSame([true, false, true, true, false, false], $results['days']);
        self::assertSame([true, false, true, true, true, false, false], $results['months']);
    }

    public function testDaysAreFormattedInThePageLanguage(): void
    {
        $results = $this->runInNode(['formatted' => [
            ['entry' => ['f' => '2026-03-03', 't' => null], 'locale' => 'en-GB', 'withYear' => false],
            ['entry' => ['f' => '2026-03-03', 't' => null], 'locale' => 'en-GB', 'withYear' => true],
            ['entry' => ['f' => null, 't' => null], 'locale' => 'en-GB', 'withYear' => false],
        ]])['formatted'];

        self::assertSame(['3 Mar', '3 Mar 2026', ''], $results);
    }

    /**
     * The browser writes and places an index day as that day whatever the visitor's zone - it is read in UTC, never on
     * the visitor's clock (west of UTC Monday 5 October must not become Sunday the 4th, in Auckland not Tuesday the 6th)
     */
    public function testADayIsTheSameDayInEveryVisitorZone(): void
    {
        $monday = ['f' => '2026-10-05', 't' => null];

        foreach (['America/Los_Angeles', 'America/New_York', 'UTC', 'Europe/Prague', 'Pacific/Auckland'] as $zone) {
            $results = $this->runInNode([
                'formatted' => [['entry' => $monday, 'locale' => 'en-GB', 'withYear' => true]],
                'dates' => [
                    ['from' => '2026-10-05', 'lang' => 'en', 'skeleton' => 'yMMMd'],
                    ['from' => '2026-10-05', 'to' => '2026-10-06', 'lang' => 'en', 'skeleton' => 'MMMd'],
                ],
                'days' => [
                    ['entry' => $monday, 'day' => '2026-10-04'],
                    ['entry' => $monday, 'day' => '2026-10-05'],
                    ['entry' => $monday, 'day' => '2026-10-06'],
                ],
            ], $zone);

            self::assertSame(['5 Oct 2026'], $results['formatted'], $zone);
            self::assertSame(['5 Oct 2026', '5–6 Oct'], $results['dates'], $zone);
            self::assertSame([false, true, false], $results['days'], $zone);
        }
    }

    /**
     * Server and browser write the same dates in all six languages (EventsPageDates, formatDate()/formatDayRange()) -
     * the skeletons both sides use; weekday ones are server-only (ICU versions differ on their commas)
     */
    public function testServerAndBrowserWriteTheSameDates(): void
    {
        $translator = new class implements TranslatorInterface {
            /**
             * @param array<string, mixed> $parameters
             */
            public function trans(string $id, array $parameters = [], null|string $domain = null, null|string $locale = null): string
            {
                return $id;
            }

            public function getLocale(): string
            {
                return 'en';
            }
        };
        $dates = new EventsPageDates($translator);
        $utc = new DateTimeZone('UTC');

        $cases = [];

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $lang) {
            foreach (['yMMMM', 'yMMM', 'MMMd', 'yMMMd', 'MMM'] as $skeleton) {
                $cases[] = ['from' => '2026-10-12', 'lang' => $lang, 'skeleton' => $skeleton];
            }

            foreach (
                [
                ['2026-10-10', '2026-10-11', 'MMMd'],
                ['2025-10-10', '2025-10-11', 'yMMMd'],
                ['2025-10-30', '2025-11-02', 'yMMMd'],
                ['2025-10-30', '2025-11-02', 'MMMd'],
                ['2025-12-30', '2026-01-02', 'yMMMd'],
                ['2025-03-03', '2025-06-24', 'MMM'],
                ['2025-03-03', '2025-06-24', 'yMMM'],
                ['2025-03-03', '2025-03-24', 'MMM'],
                ] as [$from, $to, $skeleton]
            ) {
                $cases[] = ['from' => $from, 'to' => $to, 'lang' => $lang, 'skeleton' => $skeleton];
            }
        }

        $expected = array_map(static function (array $case) use ($dates, $utc): string {
            $from = new DateTimeImmutable($case['from'], $utc);

            return isset($case['to'])
                ? $dates->range($from, new DateTimeImmutable($case['to'], $utc), $case['skeleton'], $case['lang'])
                : $dates->format($from, $case['skeleton'], $case['lang']);
        }, $cases);

        self::assertSame($expected, $this->runInNode(['dates' => $cases])['dates']);

        // And they read like the language writes them
        self::assertSame(
            ['October 2026', '10–11 Oct', 'Oktober 2026', '10.–11. Okt.', 'říjen 2026', '30. 10. – 2. 11. 2025', '2026年10月', '2025年10月10日–11日'],
            [
                $dates->format(new DateTimeImmutable('2026-10-01', $utc), 'yMMMM', 'en'),
                $dates->range(new DateTimeImmutable('2026-10-10', $utc), new DateTimeImmutable('2026-10-11', $utc), 'MMMd', 'en'),
                $dates->format(new DateTimeImmutable('2026-10-01', $utc), 'yMMMM', 'de'),
                $dates->range(new DateTimeImmutable('2026-10-10', $utc), new DateTimeImmutable('2026-10-11', $utc), 'MMMd', 'de'),
                $dates->format(new DateTimeImmutable('2026-10-01', $utc), 'yMMMM', 'cs'),
                $dates->range(new DateTimeImmutable('2025-10-30', $utc), new DateTimeImmutable('2025-11-02', $utc), 'yMMMd', 'cs'),
                $dates->format(new DateTimeImmutable('2026-10-01', $utc), 'yMMMM', 'ja'),
                $dates->range(new DateTimeImmutable('2025-10-10', $utc), new DateTimeImmutable('2025-10-11', $utc), 'yMMMd', 'ja'),
            ],
        );
    }

    /**
     * The detail pages' times (detail-pages.md "Times and time zones"): the browser writes a start time like the server
     * (EventsPageDates::time()) in all six languages - fixed instants only, never the fixtures' moving dates
     */
    public function testServerAndBrowserWriteTheSameTimes(): void
    {
        $dates = new EventsPageDates(self::translator());
        $cases = [];

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $lang) {
            foreach ([['2026-06-17T02:00:00Z', 'America/New_York'], ['2026-06-17T02:05:00Z', 'Europe/Prague'], ['2026-12-31T23:30:00Z', 'Asia/Tokyo']] as [$instant, $zone]) {
                $cases[] = ['instant' => $instant, 'zone' => $zone, 'lang' => $lang];
            }
        }

        $expected = array_map(
            static fn (array $case): string => $dates->time(new DateTimeImmutable($case['instant']), $case['zone'], $case['lang']),
            $cases,
        );

        self::assertSame($expected, $this->runInNode(['times' => $cases])['times']);
        self::assertSame(['22:00', '04:05', '08:30'], array_slice($expected, 0, 3));
    }

    public function testTheVisitorsOwnTime(): void
    {
        // 22:00 on 16 June in New York
        $instant = '2026-06-17T02:00:00Z';

        $results = $this->runInNode(['visitor' => [
            ['instant' => $instant, 'eventZone' => 'America/New_York', 'lang' => 'en', 'visitorZone' => 'America/New_York'],
            ['instant' => $instant, 'eventZone' => 'America/New_York', 'lang' => 'en', 'visitorZone' => 'Europe/Prague'],
            ['instant' => $instant, 'eventZone' => 'America/New_York', 'lang' => 'en', 'visitorZone' => 'America/Los_Angeles'],
            ['instant' => $instant, 'eventZone' => 'America/New_York', 'lang' => 'en', 'visitorZone' => 'Asia/Tokyo'],
            ['instant' => $instant, 'eventZone' => 'America/New_York', 'lang' => 'en', 'visitorZone' => 'Not/A_Zone'],
            ['instant' => $instant, 'eventZone' => 'America/New_York', 'lang' => 'en', 'visitorZone' => ''],
            // 01:00 in Prague is 19:00 the day before in New York
            ['instant' => '2026-06-16T23:00:00Z', 'eventZone' => 'Europe/Prague', 'lang' => 'en', 'visitorZone' => 'America/New_York'],
        ]])['visitor'];

        self::assertNull($results[0], 'the same zone - nothing added');
        self::assertSame(['time' => '04:00', 'zone' => 'Central European Time', 'dayShift' => 1], $results[1]);
        self::assertSame(['time' => '19:00', 'zone' => 'Pacific Time', 'dayShift' => 0], $results[2]);
        self::assertNotNull($results[3]);
        self::assertSame(1, $results[3]['dayShift']);
        self::assertSame('11:00', $results[3]['time']);
        self::assertNull($results[4], 'an invalid zone');
        self::assertNull($results[5], 'no zone');
        self::assertSame(['time' => '19:00', 'zone' => 'Eastern Time', 'dayShift' => -1], $results[6]);
    }

    public function testZoneLabels(): void
    {
        $results = $this->runInNode(['zones' => [
            ['zone' => 'Europe/Prague', 'lang' => 'en', 'instant' => '2026-06-17T02:00:00Z'],
            ['zone' => 'America/New_York', 'lang' => 'en', 'instant' => '2026-06-17T02:00:00Z'],
            ['zone' => 'Europe/Prague', 'lang' => 'de', 'instant' => '2026-06-17T02:00:00Z'],
            // No generic name of its own: the zone id's last segment, not an offset
            ['zone' => 'Etc/GMT-3', 'lang' => 'en', 'instant' => '2026-06-17T02:00:00Z'],
            ['zone' => 'Nowhere/Port_Town', 'lang' => 'en', 'instant' => '2026-06-17T02:00:00Z'],
        ]])['zones'];

        $dates = new EventsPageDates(self::translator());

        self::assertSame(['Central European Time', 'Eastern Time'], array_slice($results, 0, 2));
        // The same names as the server's (ICU)
        self::assertSame([$dates->zoneName('Europe/Prague', 'en'), $dates->zoneName('America/New_York', 'en'), $dates->zoneName('Europe/Prague', 'de')], array_slice($results, 0, 3));
        self::assertSame(['GMT-3', 'Port Town'], array_slice($results, 3, 2));
    }

    /**
     * The page ships the index compact (EventsIndexFactory::compact(), docs/features/events-page/high-frequency-series.md
     * P25); the browser rebuilds exactly the entries the server reads - an edition's name, scope, country, place and
     * link from its series entry, its search text joined with its series' - so search, the calendar, the archive and
     * the country views see what they saw before
     */
    public function testTheBrowserRebuildsTheServersIndexFromTheShippedOne(): void
    {
        $small = EventsIndexExamples::smallPage();
        $weekly = EventsIndexExamples::weeklySeriesPage(200, upcoming: 3);

        $expanded = $this->runInNode(['expand' => [$small->shippedIndex, $weekly->shippedIndex]])['expanded'];

        self::assertSame(self::viaJson($small->index), $expanded[0]);
        self::assertSame(self::viaJson($weekly->index), $expanded[1]);
        // The PHP mirror (tests read rendered pages through it) gives the same
        self::assertSame($small->index, EventsIndexFactory::expand($small->shippedIndex));
        self::assertSame($weekly->index, EventsIndexFactory::expand($weekly->shippedIndex));
        self::assertSame('/series/lantern-weekly-jam/jam-no-153', $expanded[0][0]['u'], 'the link rebuilt from its series\' link');
        self::assertSame('Innsbruck, Austria', $expanded[0][1]['p'], 'its own place');
        self::assertSame('Online', $expanded[0][0]['p'], 'its series\' place');
    }

    /**
     * Every typed word in the edition's own words or its series' - its round puzzle's name too; the server's search
     * (`?q=`, EventsSearchTwigExtension over EventsPage::$index) finds the same entries
     */
    public function testAnEditionIsFoundThroughItsSeriesAndByItsPuzzle(): void
    {
        $page = EventsIndexExamples::smallPage();
        $queries = [
            'lantern 153' => [0],
            'copper lighthouse' => [0],
            'innsbruck harbor' => [1],
            // the series' own town finds its editions too
            'harbor town' => [1, 3],
            'lantern' => [0, 4],
            'riverside' => [2],
            'velvet' => [],
        ];

        $results = $this->runInNode(['search' => array_map(
            static fn (string $query): array => ['index' => $page->shippedIndex, 'query' => $query],
            array_keys($queries),
        )])['searched'];

        $server = new EventsSearchTwigExtension();

        foreach (array_keys($queries) as $position => $query) {
            self::assertSame($queries[$query], $results[$position], $query);
            self::assertSame($queries[$query], $server->searchIds($page->index, $query), 'server: ' . $query);
        }
    }

    /**
     * docs/features/events-page/README.md "Organizers": an organization (kind `o`) is found by its name, short name,
     * region and country - its card shows first, in every scope; a draft organization's name finds no card. The
     * compact index keeps the entries as they are, and the server's `?q=` search finds the same ids as the browser's.
     */
    public function testOrganizersAreFoundByNameShortNameAndPlace(): void
    {
        $page = EventsIndexExamples::organizerPage();
        [$club, $association] = [$page->organizers[0], $page->organizers[1]];
        self::assertSame(['Lakeside Does Puzzles', 'Česká skládací asociace'], [$club->name, $association->name], 'most one-time events first');
        self::assertSame([5, 6], [$club->indexId, $association->indexId], 'after the series entry');

        $queries = [
            'lakeside does puzzles' => [$club->indexId],
            'LAKESIDE' => [$club->indexId],
            'minneapolis' => [$club->indexId],
            'united states' => [$club->indexId],
            'csa' => [$association->indexId],
            'česká' => [$association->indexId],
            'ceska skladaci' => [$association->indexId],
            'czechia' => [$association->indexId],
            'quiet draft club' => [],
            'puzzles prague' => [],
            '' => [],
            '   ' => [],
        ];

        $results = $this->runInNode([
            'organizers' => array_map(static fn (string $query): array => ['index' => $page->shippedIndex, 'query' => $query], array_keys($queries)),
            'expand' => [$page->shippedIndex],
            'search' => [['index' => $page->shippedIndex, 'query' => 'lakeside does puzzles']],
            'hitsInScope' => [
                ['entry' => ['k' => 'o', 'sc' => ''], 'scope' => 'cz'],
                ['entry' => ['k' => 'o', 'sc' => ''], 'scope' => 'online'],
                ['entry' => ['k' => 'e', 'sc' => 'us'], 'scope' => 'cz'],
                ['entry' => ['k' => 'e', 'sc' => 'cz'], 'scope' => 'cz'],
                ['entry' => ['k' => 's', 'sc' => 'online'], 'scope' => 'all'],
            ],
        ]);

        foreach (array_keys($queries) as $position => $query) {
            self::assertSame($queries[$query], $results['organizers'][$position], 'organizers: ' . $query);
        }

        self::assertSame([true, true, false, true, true], $results['hitsInScope']);
        self::assertSame(self::viaJson($page->index), $results['expanded'][0]);
        self::assertSame($page->index, EventsIndexFactory::expand($page->shippedIndex));

        // The club's events (they carry its name) and its card - the same on the server
        self::assertSame([0, 1, $club->indexId], $results['searched'][0]);
        self::assertSame([0, 1, $club->indexId], new EventsSearchTwigExtension()->searchIds($page->index, 'lakeside does puzzles'));
    }

    /**
     * 200 editions of one series are still one archive line per year (docs/features/events-page/README.md "Every kind
     * of event") - the server's lines (EventsPageBuilder::archiveYears()) and the browser's (archiveLinesOf()) agree
     */
    public function testTwoHundredEditionsAreOneArchiveLinePerYearOnBothSides(): void
    {
        $page = EventsIndexExamples::weeklySeriesPage(200);
        $years = $page->archiveYears;

        self::assertGreaterThanOrEqual(2, count($years));

        $archives = $this->runInNode(['archive' => array_map(
            static fn ($year): array => ['index' => $page->shippedIndex, 'year' => $year->year],
            $years,
        )])['archives'];

        $editions = 0;

        foreach ($years as $position => $year) {
            self::assertCount(1, $year->lines, (string) $year->year);
            self::assertCount(1, $archives[$position], (string) $year->year);
            self::assertTrue($year->lines[0]->isRollUp());
            self::assertSame($year->lines[0]->indexIds, $archives[$position][0]['ids']);
            self::assertSame($year->lines[0]->editionCount, $archives[$position][0]['editions']);
            self::assertSame('Lantern Weekly Jam', $archives[$position][0]['title']);
            self::assertSame('online', $archives[$position][0]['scope']);
            $editions += $year->lines[0]->editionCount;
        }

        self::assertSame(200, $editions);
    }

    /**
     * An edition rebuilt from its compact entry is dated like the server dates its line, in all six languages
     */
    public function testCompactEntriesAreDatedLikeTheServerInEveryLanguage(): void
    {
        $page = EventsIndexExamples::weeklySeriesPage(200);
        $dates = new EventsPageDates(self::translator());
        $utc = new DateTimeZone('UTC');
        $ids = [0, 57, 199];
        $cases = [];
        $expected = [];

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $lang) {
            $cases[] = ['index' => $page->shippedIndex, 'ids' => $ids, 'lang' => $lang];
            $expected[] = array_map(static function (int $id) use ($page, $dates, $utc, $lang): string {
                $entry = $page->index[$id];
                self::assertIsString($entry['f']);

                return $dates->range(new DateTimeImmutable($entry['f'], $utc), is_string($entry['t']) ? new DateTimeImmutable($entry['t'], $utc) : null, 'MMMd', $lang);
            }, $ids);
        }

        self::assertSame($expected, $this->runInNode(['expandedDays' => $cases])['expandedDays']);
    }

    /**
     * @param list<array<string, mixed>> $index
     *
     * @return list<array<string, mixed>>
     */
    private static function viaJson(array $index): array
    {
        /** @var list<array<string, mixed>> $decoded */
        $decoded = json_decode(json_encode($index, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return $decoded;
    }

    private static function translator(): TranslatorInterface
    {
        return new class implements TranslatorInterface {
            /**
             * @param array<string, mixed> $parameters
             */
            public function trans(string $id, array $parameters = [], null|string $domain = null, null|string $locale = null): string
            {
                return $id;
            }

            public function getLocale(): string
            {
                return 'en';
            }
        };
    }

    /**
     * A line the browser builds from the index says its name (an edition's own part after a comma) and its place like the server's (events/_search_results.html.twig,
     * event_parts/_place.html.twig - EventsListUiTest pins the same markup): the flag of `c` - also before "Online",
     * with the country's name for screen readers only - never a flag without its name
     */
    public function testALinesNameAndPlaceAreTheServers(): void
    {
        $lines = $this->runInNode(['places' => [
            ['entry' => ['id' => 0, 'f' => '2025-03-05', 'sc' => 'online', 'c' => 'ca', 'p' => 'Online'], 'lang' => 'en', 'onlineLabel' => 'Online'],
            ['entry' => ['id' => 1, 'f' => '2025-03-05', 'sc' => 'online', 'c' => 'ca', 'p' => 'Online'], 'lang' => 'cs', 'onlineLabel' => 'Online'],
            ['entry' => ['id' => 2, 'f' => '2025-03-05', 'sc' => 'online', 'c' => null, 'p' => 'Online'], 'lang' => 'en', 'onlineLabel' => 'Online'],
            ['entry' => ['id' => 3, 'n' => 'Sprint League', 'en' => 'Season One', 'sl' => 'Sprint 3', 'f' => '2025-03-05', 'sc' => 'de', 'c' => 'de', 'p' => 'Hamburg, Germany'], 'lang' => 'en', 'onlineLabel' => 'Online'],
            ['entry' => ['id' => 4, 'f' => '2025-03-05', 'sc' => '', 'c' => null, 'p' => null], 'lang' => 'en', 'onlineLabel' => 'Online'],
            // The names our pages write shorter in English
            ...array_map(static fn (string $code): array => ['entry' => ['id' => 5, 'f' => '2025-03-05', 'sc' => 'online', 'c' => strtolower($code), 'p' => 'Online'], 'lang' => 'en', 'onlineLabel' => 'Online'], array_keys(CountryCode::SHORT_ENGLISH_NAMES)),
        ]])['places'];

        foreach (array_values(CountryCode::SHORT_ENGLISH_NAMES) as $at => $name) {
            self::assertStringContainsString(', ' . $name . '</span>', $lines[5 + $at]['place']);
        }

        $lines = array_slice($lines, 0, 5);

        self::assertSame('Sprint League, Season One · Sprint 3', $lines[3]['name']);

        self::assertSame([
            '<span class="ev-place ev-place-online"><span class="fi fi-ca ev-flag" aria-hidden="true"></span>Online<span class="visually-hidden">, Canada</span></span>',
            '<span class="ev-place ev-place-online"><span class="fi fi-ca ev-flag" aria-hidden="true"></span>Online<span class="visually-hidden">, Kanada</span></span>',
            '<span class="ev-place ev-place-online">Online</span>',
            '<span class="ev-place"><span class="fi fi-de ev-flag" aria-hidden="true"></span><span class="ev-place-city">Hamburg, Germany</span></span>',
            '<span class="ev-place"><span class="ev-place-city"></span></span>',
        ], array_column($lines, 'place'));
    }

    /**
     * "48 results" of a line the browser builds, in the words the server prints (event_parts/_line_results.html.twig):
     * a roll-up adds up its editions, "Results" alone where only a link is known, nothing without any
     */
    public function testALineSaysHowManyResultsThereAre(): void
    {
        self::bootKernel();
        $translator = self::getContainer()->get(TranslatorInterface::class);
        $cases = [];
        $words = [];

        foreach (['cs', 'de', 'en', 'es', 'fr', 'ja'] as $locale) {
            $message = $translator->getCatalogue($locale)->get('events_page.tag.results_count');

            foreach ([1, 2, 5, 48] as $count) {
                $cases[] = ['entries' => [['r' => true, 'rn' => $count - 1], ['r' => true, 'rn' => 1], ['r' => false, 'rn' => 0]], 'message' => $message, 'locale' => $locale];
                $words[] = $translator->trans('events_page.tag.results_count', ['%count%' => $count], locale: $locale);
            }
        }

        $cases[] = ['entries' => [['r' => true, 'rn' => 0]], 'message' => 'unused', 'locale' => 'en'];
        $cases[] = ['entries' => [['r' => false, 'rn' => 0]], 'message' => 'unused', 'locale' => 'en'];

        self::assertSame([...$words, 'Results', null], $this->runInNode(['results' => $cases])['results']);
        self::assertContains('48 results', $words);
    }

    /**
     * @param array<string, list<mixed>> $input
     *
     * @return array{scopes: list<bool>, queries: list<bool>, days: list<bool>, months: list<bool>, formatted: list<string>, dates: list<string>, times: list<string>, zones: list<string>, visitor: list<null|array{time: string, zone: string, dayShift: int}>, expanded: list<list<array<string, mixed>>>, searched: list<list<int>>, archives: list<list<array{ids: list<int>, editions: int, title: string, scope: string}>>, expandedDays: list<list<string>>, organizers: list<list<int>>, hitsInScope: list<bool>, places: list<array{name: string, place: string}>, results: list<null|string>}
     */
    private function runInNode(array $input, string $zone = 'UTC'): array
    {
        $node = new ExecutableFinder()->find('node');

        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/events-index-harness.mjs'], env: ['TZ' => $zone]);
        $process->setInput(json_encode($input + ['scopes' => [], 'queries' => [], 'days' => [], 'months' => [], 'formatted' => [], 'dates' => [], 'times' => [], 'zones' => [], 'visitor' => [], 'expand' => [], 'search' => [], 'archive' => [], 'expandedDays' => [], 'organizers' => [], 'hitsInScope' => [], 'places' => [], 'results' => []], JSON_THROW_ON_ERROR));
        $process->mustRun();

        /** @var array{scopes: list<bool>, queries: list<bool>, days: list<bool>, months: list<bool>, formatted: list<string>, dates: list<string>, times: list<string>, zones: list<string>, visitor: list<null|array{time: string, zone: string, dayShift: int}>, expanded: list<list<array<string, mixed>>>, searched: list<list<int>>, archives: list<list<array{ids: list<int>, editions: int, title: string, scope: string}>>, expandedDays: list<list<string>>, organizers: list<list<int>>, hitsInScope: list<bool>, places: list<array{name: string, place: string}>, results: list<null|string>} $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

        return $results;
    }
}
