<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Component\Insights;
use SpeedPuzzling\Web\Tests\ClonesSolvingTimes;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * The Insights live component: the URL state normalized and reflected (members-only values of a free player dropped),
 * the period select, the skill-map drill-down with its own hydrate (members only), and nothing at all for a guest -
 * its /_components endpoint included.
 */
final class InsightsComponentTest extends WebTestCase
{
    use ClonesSolvingTimes;
    use InteractsWithLiveComponents;

    /**
     * The Live endpoint answers like the page: nothing at all for somebody not signed in - the page itself sends a guest
     * to sign in, its /_components endpoint must not render a report either
     */
    public function testNothingRendersForAGuest(): void
    {
        $client = self::createClient();

        $component = $this->createLiveComponent('Insights', ['period' => 'all'], $client);
        $component->setRouteLocale('en');
        $crawler = $component->render()->crawler();

        self::assertCount(0, $crawler->filter('.ins-sec'));
        self::assertCount(0, $crawler->filter('[data-testid="insights-filters"]'));

        $component->call('toggleDrill', ['segment' => 'difficulty:3']);
        self::assertCount(0, $component->render()->crawler()->filter('[data-testid="insights-drill"]'));
    }

    public function testAFreePlayerKeepsOnlyTheFreeFilters(): void
    {
        $client = $this->client(player: PlayerFixture::PLAYER_REGULAR);
        $this->growResults($client, PlayerFixture::PLAYER_REGULAR, 20);

        $component = $this->createLiveComponent('Insights', [
            'period' => 'all',
            'results' => 'first',
            'weekdays' => ['6', '7'],
            'pieces' => '500',
        ], $client);
        $component->setRouteLocale('en');
        $crawler = $component->render()->crawler();

        /** @var Insights $insights */
        $insights = $component->component();
        self::assertSame('6m', $insights->when, 'members-only period dropped to the free default');
        self::assertNull($insights->period);
        self::assertNull($insights->results);
        self::assertSame([], $insights->weekdays);
        self::assertSame('500', $insights->pieces, 'the piece count is free');
        // The props are normalized at mount, and this helper renders from them: nothing is left to strip - the
        // notice belongs to the request that carried the link (InsightsControllerTest covers it on the page)
        self::assertCount(0, $crawler->filter('.ins-filters__stripped'));
        self::assertCount(1, $crawler->filter('#insights-when option[value="6m"][selected]'));

        // Free players get no drill-down even when they ask the endpoint for one
        $component->call('toggleDrill', ['segment' => 'difficulty:3']);
        self::assertCount(0, $component->render()->crawler()->filter('[data-testid="insights-drill"]'));
    }

    public function testAMemberPicksAPastYearAndDrillsIntoARow(): void
    {
        $client = $this->client(player: PlayerFixture::PLAYER_WITH_STRIPE);
        $this->growResults($client, PlayerFixture::PLAYER_WITH_STRIPE, 40);

        $component = $this->createLiveComponent('Insights', ['period' => 'all'], $client);
        $component->setRouteLocale('en');
        $rows = $component->render()->crawler()->filter('.ls-list .ins-srow');
        self::assertGreaterThan(0, $rows->count(), 'the grown member has a skill map');
        $segmentId = (string) $rows->first()->attr('data-live-segment-param');

        /** @var Insights $insights */
        $insights = $component->component();
        self::assertSame('all', $insights->when);

        $component->call('toggleDrill', ['segment' => $segmentId]);
        $drill = $component->render()->crawler()->filter('[data-testid="insights-drill"]');
        self::assertCount(1, $drill);
        self::assertGreaterThan(0, $drill->filter('.puzzle-row-compact')->count());

        // Tapping the open row closes it
        $component->call('toggleDrill', ['segment' => $segmentId]);
        self::assertCount(0, $component->render()->crawler()->filter('[data-testid="insights-drill"]'));

        // The period select: a past year sets period + year, a preset clears the year again
        $year = (string) ((int) self::getContainer()->get(ClockInterface::class)->now()->format('Y') - 1);
        $component->set('when', Insights::WHEN_PAST_YEAR_PREFIX . $year);
        /** @var Insights $insights */
        $insights = $component->component();
        self::assertSame('past_year', $insights->period);
        self::assertSame($year, $insights->year);

        $component->set('when', '12m');
        /** @var Insights $insights */
        $insights = $component->component();
        self::assertSame('12m', $insights->period);
        self::assertNull($insights->year);
    }

    /**
     * Each choice is a pill of its own with a ×; "Clear all" takes the filters away and leaves the period
     */
    public function testEveryChosenFilterIsAPillAndThePeriodStays(): void
    {
        $client = $this->client(player: PlayerFixture::PLAYER_WITH_STRIPE);
        $this->growResults($client, PlayerFixture::PLAYER_WITH_STRIPE, 20);

        $component = $this->createLiveComponent('Insights', [
            'period' => 'all',
            'results' => 'first',
            'weekdays' => ['6', '7'],
            'pieces' => '500',
            'difficulty' => ['3', '0'],
            'brands' => [ManufacturerFixture::MANUFACTURER_RAVENSBURGER, ManufacturerFixture::MANUFACTURER_TREFL],
        ], $client);
        $component->setRouteLocale('en');
        $chosen = static fn (): array => $component->render()->crawler()->filter('.filter-pill--chosen .filter-pill-open')->each(static fn (Crawler $pill): string => trim($pill->text()));
        self::assertSame(['500 pieces', 'First tries', 'Difficulty: Unknown', 'Average', 'Ravensburger', 'Trefl', 'Saturday', 'Sunday'], $chosen());

        // "Unknown" is no level of its own: its value is 0
        $component->call('removeFilter', ['filter' => 'difficulty', 'value' => '0']);
        $component->call('removeFilter', ['filter' => 'brand', 'value' => ManufacturerFixture::MANUFACTURER_TREFL]);
        $component->call('removeFilter', ['filter' => 'weekdays', 'value' => '6']);
        self::assertSame(['500 pieces', 'First tries', 'Average', 'Ravensburger', 'Sunday'], $chosen());

        $component->call('clearFilters');
        self::assertSame([], $chosen());
        self::assertCount(1, $component->render()->crawler()->filter('#insights-when option[value="all"][selected]'));
    }

    /**
     * A past year from a link that is not among the offered years (no results that year) keeps its own option -
     * the select never falls back to the first option, which Live would write back as the period
     */
    public function testAPastYearWithoutResultsKeepsItsOption(): void
    {
        $client = $this->client(player: PlayerFixture::PLAYER_WITH_STRIPE);
        $this->growResults($client, PlayerFixture::PLAYER_WITH_STRIPE, 12);

        $component = $this->createLiveComponent('Insights', ['period' => 'past_year', 'year' => '2001'], $client);
        $component->setRouteLocale('en');
        $crawler = $component->render()->crawler();

        $selected = $crawler->filter('#insights-when option[selected]');
        self::assertCount(1, $selected);
        self::assertSame(Insights::WHEN_PAST_YEAR_PREFIX . '2001', $selected->attr('value'));
        self::assertSame('2001', trim($selected->text()));

        /** @var Insights $insights */
        $insights = $component->component();
        self::assertSame(Insights::WHEN_PAST_YEAR_PREFIX . '2001', $insights->when);
        self::assertSame('past_year', $insights->period);
    }

    /**
     * "Custom dates" with no day chosen yet keeps the select and shows the date fields - the empty range used to fall
     * back to the default period, which hid the fields again, so nobody could pick a day (Asma, 2026-12-18)
     */
    public function testAMemberPicksExactDatesAndGetsTheDateFields(): void
    {
        $client = $this->client(player: PlayerFixture::PLAYER_WITH_STRIPE);
        $this->growResults($client, PlayerFixture::PLAYER_WITH_STRIPE, 12);

        $component = $this->createLiveComponent('Insights', [], $client);
        $component->setRouteLocale('en');
        self::assertCount(0, $component->render()->crawler()->filter('.filter-row-dates'));

        $component->set('when', 'custom');
        $crawler = $component->render()->crawler();

        /** @var Insights $insights */
        $insights = $component->component();
        self::assertSame('custom', $insights->when);
        self::assertSame('custom', $insights->period);
        self::assertCount(1, $crawler->filter('#insights-when option[value="custom"][selected]'));
        self::assertCount(1, $crawler->filter('.filter-row-dates [data-model="on(change)|from"]'));
        self::assertCount(1, $crawler->filter('.filter-row-dates [data-model="on(change)|to"]'));
        self::assertCount(0, $crawler->filter('.filter-row-dates input[id]'), 'Live carries a field with an id over into the fresh box, without its picker');

        // The first day picked: the range is used, the fields stay for the second one
        $component->set('from', '2025-01-01');
        $crawler = $component->render()->crawler();
        /** @var Insights $insights */
        $insights = $component->component();
        self::assertSame('custom', $insights->period);
        self::assertSame('2025-01-01', $insights->from);
        self::assertCount(2, $crawler->filter('.filter-row-dates .date-picker'));

        // A preset afterwards clears the days and the fields go
        $component->set('when', '12m');
        /** @var Insights $insights */
        $insights = $component->component();
        self::assertSame('12m', $insights->period);
        self::assertNull($insights->from);
        self::assertCount(0, $component->render()->crawler()->filter('.filter-row-dates'));
    }

    /**
     * A free player who sends "custom" anyway (an old link) gets the free default, no date fields
     */
    public function testAFreePlayerGetsNoDateFieldsForExactDates(): void
    {
        $client = $this->client(player: PlayerFixture::PLAYER_REGULAR);

        $component = $this->createLiveComponent('Insights', ['period' => 'custom'], $client);
        $component->setRouteLocale('en');
        $crawler = $component->render()->crawler();

        /** @var Insights $insights */
        $insights = $component->component();
        self::assertNull($insights->period);
        self::assertCount(0, $crawler->filter('.filter-row-dates'));
    }

    /**
     * Repeats that take longer than the first attempt: the chart goes on above "1st" and the sentence stays kind - no
     * minus, no "0% faster"
     *
     * @param list<float> $ratios from the 1st, 2nd and 3rd attempt to the next one
     * @param non-empty-string $sentence
     */
    #[DataProvider('provideRepeats')]
    public function testTheLearningCurveOfEveryKindOfRepeats(array $ratios, string $sentence, int $axisBegins, string $secondTooltip): void
    {
        $client = $this->client(player: PlayerFixture::PLAYER_WITH_STRIPE);
        $this->growResults($client, PlayerFixture::PLAYER_WITH_STRIPE, 20);
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('DELETE FROM player_improvement_ratio WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);

        foreach ($ratios as $index => $ratio) {
            $connection->executeStatement(
                'INSERT INTO player_improvement_ratio (id, player_id, from_attempt, median_ratio, sample_size, computed_at) VALUES (gen_uuid_v7(), :id, :attempt, :ratio, 10, ' . TestClock::SQL_NOW . ')',
                ['id' => PlayerFixture::PLAYER_WITH_STRIPE, 'attempt' => $index + 1, 'ratio' => $ratio],
            );
        }

        $component = $this->createLiveComponent('Insights', ['period' => 'all'], $client);
        $component->setRouteLocale('en');
        $section = $component->render()->crawler()->filter('#insights-learning');

        self::assertStringStartsWith($sentence, $section->filter('.ins-take')->text());
        self::assertDoesNotMatchRegularExpression('/[-−]\d|\b0% faster/', $section->filter('.ins-take')->text());

        /** @var array{options: array{scales: array{x: array{title?: array{text: string}}, y: array{min: int}}, plugins: array{comparisonChart: array{tooltips: list<list<array{lines: list<string>}>>, ticks: array{y: list<array{int, string}>}}}}} $chart */
        $chart = json_decode((string) $section->filter('canvas')->attr('data-symfony--ux-chartjs--chart-view-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($axisBegins, $chart['options']['scales']['y']['min']);
        self::assertSame($axisBegins === 0 ? null : '↑ longer · ↓ faster', $chart['options']['scales']['x']['title']['text'] ?? null);
        $settings = $chart['options']['plugins']['comparisonChart'];
        self::assertSame($secondTooltip, $settings['tooltips'][0][1]['lines'][0]);
        self::assertContains([0, '1st'], $settings['ticks']['y']);
        self::assertSame($axisBegins === 0 ? '1st' : '+' . -$axisBegins . '%', $settings['ticks']['y'][0][1]);
    }

    /**
     * @return iterable<string, array{list<float>, non-empty-string, int, string}>
     */
    public static function provideRepeats(): iterable
    {
        $joy = 'And a repeat is also for the joy of it.';

        yield 'faster each time' => [[0.9, 0.95, 1.0], 'Your second attempt is 10% faster than the first', 0, '10% faster than the first attempt'];
        yield 'longer each time' => [[1.07, 1.0, 1.0], 'Your first attempts are hard to beat, even for you. ' . $joy, -10, '7% longer than the first attempt'];
        yield 'a hair longer reads as fast' => [[1.003, 1.0, 1.0], 'Your second attempt is as fast as the first. ' . $joy, -5, 'As fast as the first attempt'];
        yield 'longer, then faster' => [[1.03, 0.9, 1.0], 'Your first attempts are hard to beat, even for you. But by the fourth you are 7% faster.', -5, '3% longer than the first attempt'];
    }

    /**
     * Less time = faster = minus, and it stands on the left: the axis, the colours, the tooltips and the hidden table
     */
    public function testAgainstTheMedianFasterStandsOnTheLeftWithAMinus(): void
    {
        $client = $this->client(player: PlayerFixture::PLAYER_WITH_STRIPE);
        $this->growResults($client, PlayerFixture::PLAYER_WITH_STRIPE, 20);

        $component = $this->createLiveComponent('Insights', ['period' => 'all'], $client);
        $component->setRouteLocale('en');
        $section = $component->render()->crawler()->filter('#insights-median');

        /** @var array{data: array{datasets: array{array{data: list<array{x: float, y: int}>, backgroundColor: list<string>}}}, options: array{scales: array{x: array{min: int, max: int, title: array{text: string}}}, plugins: array{comparisonChart: array{tooltips: array{list<null|array{title: string}>}, ticks: array{x: list<array{int, string}>}}}}} $chart */
        $chart = json_decode((string) $section->filter('canvas')->attr('data-symfony--ux-chartjs--chart-view-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('← faster than the median solver · slower →', $chart['options']['scales']['x']['title']['text']);
        $settings = $chart['options']['plugins']['comparisonChart'];
        self::assertSame([[-40, '−40%'], [-20, '−20%'], [0, '0'], [20, '+20%'], [40, '+40%']], $settings['ticks']['x']);

        $dataset = $chart['data']['datasets'][0];
        self::assertSame(-57.5, $dataset['data'][0]['x']);
        $sides = [];

        foreach ($dataset['data'] as $index => $bar) {
            $faster = $bar['x'] < 0;
            self::assertSame($faster ? 'var(--chart-you)' : 'var(--chart-you-soft)', $dataset['backgroundColor'][$index]);

            if ($bar['y'] > 0) {
                self::assertMatchesRegularExpression('/^(\d+-\d+|More than 55)% ' . ($faster ? 'faster' : 'slower') . '$/', $settings['tooltips'][0][$index]['title'] ?? '');
                $sides[] = $settings['tooltips'][0][$index]['title'] ?? '';
            }
        }

        self::assertStringEndsWith('faster', $sides[0]);
        self::assertSame('More than 55% slower', $sides[count($sides) - 1], 'the end bar holds everything beyond it');
        self::assertSame($sides, $section->filter('[data-testid="insights-histogram-table"] tbody th')->each(static fn (Crawler $cell): string => trim($cell->text())));
    }

    /**
     * How far a row is from the usual and how many results stand behind it: on every screen, read without the parts that screen
     * hides. A player missed both on a phone, "About usual" had lost its percent everywhere.
     */
    public function testEveryRowOfTheSkillMapSaysItsPercentAndItsResultsOnEveryScreen(): void
    {
        $client = $this->client(player: PlayerFixture::PLAYER_WITH_STRIPE);
        $this->growResults($client, PlayerFixture::PLAYER_WITH_STRIPE, 60);
        $component = $this->createLiveComponent('Insights', ['period' => 'all'], $client);
        $component->setRouteLocale('en');
        $verdicts = [];

        $page = $component->render()->crawler();
        self::assertGreaterThan(0, $page->filter('.puzzle-row-meta > span')->count());
        self::assertCount(0, $page->filter('.puzzle-row [class*="d-none"]'), 'a fact in a list of puzzles that a phone leaves out');
        // The place and the own best time are a line of their own, never the end of pieces and brand
        $places = $page->filter('[data-testid="insights-close-calls-list"] .puzzle-row-more-facts')->each(static fn (Crawler $line): string => trim($line->text()));
        self::assertNotEmpty($places);
        self::assertSame($places, preg_grep('/^#\d+ best [\d:]+$/', $places));

        $page->filter('#insights-skills .ins-srow')->each(static function (Crawler $row) use (&$verdicts): void {
            $count = trim($row->filter('.ins-srow__n')->text());
            $results = $count === '1' ? '1 result' : $count . ' results';
            $phone = self::shownOn('phone', $row);
            $computer = self::shownOn('computer', $row);
            self::assertMatchesRegularExpression('/^\d+$/', $count);

            if (str_contains($phone, 'Not sure yet')) {
                self::assertStringNotContainsString('%', $phone . $computer);
                self::assertStringEndsWith('Not sure yet ' . $results, $phone);
                self::assertStringEndsWith($count . ' Not sure yet', $computer);
                $verdicts['Not sure yet'] = true;

                return;
            }

            self::assertSame(1, preg_match('/(Strength|Weak spot|About usual) ((?:[1-9]\d*% (?:faster|slower))|0%) ' . preg_quote($results, '/') . '$/', $phone, $said), $phone);
            [, $verdict, $size] = $said;
            self::assertStringEndsWith($count . ' ' . $size . ' · ' . $verdict, $computer);
            $verdicts[$verdict] = true;
        });

        self::assertArrayHasKey('About usual', $verdicts);

        // Nothing else hides them: the classes above are the only way out of the page
        $styles = (string) file_get_contents(dirname(__DIR__, 2) . '/assets/styles/_insights.scss');
        self::assertSame(1, preg_match('/\n\.ins-srow \{\n.*?\n\}\n/s', $styles, $row), 'the styles of a row');
        self::assertStringNotContainsString('display: none', $row[0]);
        self::assertSame(1, preg_match('/\n\.ins-stag \{\n.*?\n\}\n/s', $styles, $pill), 'the styles of its pill');
        self::assertStringNotContainsString('display: none', $pill[0]);
    }

    /**
     * The words of a part as a phone or a computer shows them: without what Bootstrap's classes hide there
     *
     * @param 'phone'|'computer' $screen
     */
    private static function shownOn(string $screen, Crawler $part): string
    {
        $hidden = sprintf('[not(ancestor-or-self::*[contains(concat(" ", normalize-space(@class), " "), " %s ")])]', $screen === 'phone' ? 'd-none' : 'd-md-none');

        return implode(' ', array_filter($part->filterXPath('descendant-or-self::*' . $hidden . '/text()')->each(
            static fn (Crawler $text): string => trim($text->text()),
        ), static fn (string $text): bool => $text !== ''));
    }

    /**
     * The rest of the page keeps the same rule: a strip or bar left of the middle is faster, and only there stands a minus
     */
    public function testFasterIsAMinusOnTheLeftInTheStripsAndBars(): void
    {
        $client = $this->client(player: PlayerFixture::PLAYER_WITH_STRIPE);
        $this->growResults($client, PlayerFixture::PLAYER_WITH_STRIPE, 60);

        /** @var Connection $connection */
        $connection = $client->getContainer()->get(Connection::class);
        $connection->executeStatement(
            "UPDATE puzzle_solving_time SET seconds_to_solve = CASE WHEN p.pieces_count <= 500 THEN 2000 ELSE 2700 END + (EXTRACT(DAY FROM tracked_at)::int % 7) * 10
             FROM puzzle p WHERE p.id = puzzle_solving_time.puzzle_id AND player_id = :player AND puzzling_type = 'solo'",
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE],
        );

        $component = $this->createLiveComponent('Insights', ['period' => 'all'], $client);
        $component->setRouteLocale('en');
        $page = $component->render()->crawler();
        $seen = [];

        $page->filter('#insights-skills .ins-srow')->each(static function (Crawler $row) use (&$seen): void {
            $dot = $row->filter('.ins-strip__dot');

            if ($dot->count() === 0 || preg_match('/^[1-9]\d*% (faster|slower)/', self::shownOn('phone', $row->filter('.ins-srow__facts')), $size) !== 1) {
                return;
            }

            $faster = $size[1] === 'faster';
            self::assertSame($faster, (float) substr($dot->attr('style') ?? '', strlen('left: ')) < 50.0, $row->text());
            $seen[$faster ? 'strength' : 'weak spot'] = true;
        });

        $bars = $page->filter('[data-testid="insights-breaks"] li')->each(static function (Crawler $row): bool {
            $bar = $row->filter('.ins-pace__bar');
            $value = trim($row->filter('.ins-pace__value')->text());

            if ($bar->count() === 0 || $value === '0%') {
                return false;
            }

            self::assertStringStartsWith(str_starts_with($value, '−') ? 'right: 50%' : 'left: 50%', $bar->attr('style') ?? '', $value);

            return true;
        });

        self::assertEqualsCanonicalizing(['strength', 'weak spot'], array_keys($seen));
        self::assertContains(true, $bars);

        /** @var array{options: array{plugins: array{comparisonChart: array{ticks: array{y: list<array{int, string}>}}}}} $form */
        $form = json_decode((string) $page->filter('#insights-form canvas')->attr('data-symfony--ux-chartjs--chart-view-value'), true, flags: JSON_THROW_ON_ERROR);

        foreach ($form['options']['plugins']['comparisonChart']['ticks']['y'] as [$height, $label]) {
            self::assertSame($height === 0 ? 'median' : ($height > 0 ? '−' : '+') . abs($height) . '%', $label, 'getting better climbs, and it is less time');
        }
    }

    private function client(string $player): KernelBrowser
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, $player);

        return $client;
    }

    private function growResults(KernelBrowser $client, string $playerId, int $count): void
    {
        /** @var Connection $connection */
        $connection = $client->getContainer()->get(Connection::class);

        /** @var list<string> $times */
        $times = $connection->fetchFirstColumn(
            "SELECT id::text FROM puzzle_solving_time WHERE player_id = :player AND puzzling_type = 'solo' AND seconds_to_solve > 0 ORDER BY id",
            ['player' => $playerId],
        );

        for ($i = 0; $i < $count; $i++) {
            $this->cloneSolvingTime($times[$i % count($times)], [
                'days_ago' => ($i * 9) % 700 + 1,
                // Half of them first tries: "your usual" (the form) rests on first tries
                'first_attempt' => $i % 2 === 0,
                'seconds_to_solve' => 1800 + ($i * 137) % 1500,
            ]);
        }

        $connection->executeStatement(
            'UPDATE puzzle_statistics SET median_time_solo = 2400, solved_times_solo_count = GREATEST(solved_times_solo_count, 10)
             WHERE puzzle_id IN (SELECT puzzle_id FROM puzzle_solving_time WHERE player_id = :player)',
            ['player' => $playerId],
        );
    }
}
