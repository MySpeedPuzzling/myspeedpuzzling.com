<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use SpeedPuzzling\Web\Component\PlayerStatistics;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;
use Twig\Environment;
use Twig\Extension\CoreExtension;

/**
 * The statistics page's component (docs/features/player-statistics.md): what a member sees, what a free viewer sees,
 * and that the members' filters never reach a free viewer's numbers.
 */
final class PlayerStatisticsTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    public function testMemberSeesEverySectionAndCanFilter(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->statistics($client, PlayerFixture::PLAYER_REGULAR);
        $html = $component->render()->toString();

        self::assertStringContainsString('data-testid="statistics-tiles"', $html);
        self::assertStringContainsString('data-controller="statistics-activity"', $html);
        self::assertCount(1, new Crawler($html)->filter('#statistics-filters.filter-sheet'));
        self::assertStringContainsString('id="filter-first_tries" class="filter-pill" aria-pressed="false"', preg_replace('/\s+/', ' ', $html) ?? '');
        self::assertStringNotContainsString('data-testid="statistics-upsell"', $html);
        // Records are the shared numbers in their card, the puzzle solved most with its picture and its link
        $records = new Crawler($html)->filter('[data-testid="statistics-records"].numbers--bare');
        self::assertSame('Biggest puzzle', $records->filter('dt')->first()->text());
        self::assertCount(1, $records->filter('.has-picture > .numbers__picture > img[alt=""]'));
        self::assertStringStartsWith('/en/puzzle/', (string) $records->filter('.has-picture a.numbers__link')->attr('href'));
        // What the chart counts: the script picks another one by these, and Live leaves the pick alone
        $metrics = new Crawler($html)->filter('.seg-switch[data-live-ignore] [data-statistics-activity-target="metric"][data-action="statistics-activity#choose"]');
        self::assertSame([['puzzles', 'true'], ['time', 'false'], ['pieces', 'false']], $metrics->extract(['data-metric', 'aria-pressed']));
        $solvesBefore = $this->solvesTile($html);

        $component->set('firstTries', '1');
        self::assertSame(200, $component->response()->getStatusCode());
        $filtered = $component->render()->toString();

        // Its pill is on, "Filters" counts it, and the numbers answer it
        $row = new Crawler($filtered)->filter('[data-testid="statistics-filters"]');
        self::assertSame('First tries', trim($row->filter('.filter-pill[aria-pressed="true"]')->text()));
        self::assertSame('1', $row->filter('.filter-pill-count')->text());
        self::assertLessThanOrEqual($solvesBefore, $this->solvesTile($filtered));
    }

    /** A row of their own under the two columns, so that no hole is left under the personal bests; beside a card without them */
    public function testRecordsStandUnderTheColumnsOnlyWithPersonalBests(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $component = $this->statistics($client, PlayerFixture::PLAYER_REGULAR);
        $places = static function () use ($component): array {
            $page = new Crawler($component->render()->toString());

            return array_map(static fn(string $where): int => $page->filter($where)->count(), [
                'bests' => '[data-testid="statistics-bests"]',
                'records' => '[data-testid="statistics-records"]',
                'in the columns' => '.pstats-columns [data-testid="statistics-records"]',
            ]);
        };

        // All time has no personal bests
        self::assertSame(['bests' => 0, 'records' => 1, 'in the columns' => 1], $places());

        $component->set('from', '2025-01-01');
        $component->set('to', TestClock::now()->format('Y-m-d'));
        self::assertSame(['bests' => 1, 'records' => 1, 'in the columns' => 0], $places());
    }

    public function testMemberPicksOwnDatesOneByOne(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->statistics($client, PlayerFixture::PLAYER_REGULAR);

        // Each date input is a request of its own: the first one waits for the second
        $component->set('from', '2025-01-01');
        $waiting = $component->component();
        self::assertInstanceOf(PlayerStatistics::class, $waiting);
        self::assertSame('2025-01-01', $waiting->from);
        self::assertNull($waiting->to);

        $component->set('to', '2025-12-31');
        $range = $component->component();
        self::assertInstanceOf(PlayerStatistics::class, $range);
        self::assertSame('2025-01-01', $range->from);
        self::assertSame('2025-12-31', $range->to);
        self::assertNull($range->showAll);
        self::assertSame(200, $component->response()->getStatusCode());
    }

    public function testFreeViewerGetsCountsAndAMadeUpPreviewOnly(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);

        $component = $this->statistics($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $html = $component->render()->toString();

        self::assertStringContainsString('data-testid="statistics-tiles"', $html);
        self::assertStringContainsString('data-testid="statistics-upsell"', $html);
        self::assertStringContainsString('data-testid="filters-locked"', $html);

        // None of the members' data is in the page: no chart data, no filter sheet, no personal bests
        self::assertStringNotContainsString('data-statistics-activity-data-value', $html);
        self::assertCount(0, new Crawler($html)->filter('.filter-sheet, .filter-part, [data-filter-opens]'));
        self::assertStringNotContainsString('pstats-best__time', $html);

        // The shape above the list of what members see holds no text and no number
        self::assertSame('', trim($component->render()->crawler()->filter('[data-testid="statistics-upsell"] .members-glass__shape[aria-hidden="true"]')->text()));
    }

    public function testAChosenFilterIsAPillWithItsOwnWayOut(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->statistics($client, PlayerFixture::PLAYER_REGULAR);
        $component->set('showAll', true);
        $all = $this->solvesTile($component->render()->toString());

        $component->set('pieces', ['500', '1000']);
        $component->set('brands', ['Ravensburger']);
        $component->set('where', 'home');
        self::assertSame(['500 pieces', '1000 pieces', 'Ravensburger', 'At home'], $this->chosen($component));

        $component->call('removeFilter', ['filter' => 'pieces', 'value' => '500']);
        self::assertSame(['1000 pieces', 'Ravensburger', 'At home'], $this->chosen($component));

        $component->call('removeFilter', ['filter' => 'where']);
        $component->call('removeFilter', ['filter' => 'brand', 'value' => 'Ravensburger']);
        self::assertSame(['1000 pieces'], $this->chosen($component));

        $component->call('removeFilter', ['filter' => 'pieces', 'value' => '1000']);
        self::assertSame([], $this->chosen($component));
        self::assertSame($all, $this->solvesTile($component->render()->toString()));
    }

    public function testFreeViewersFiltersAreStripped(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_REGULAR);

        $component = $this->statistics($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $solves = $this->solvesTile($component->render()->toString());

        // A hand-made URL with members' filters: the free page ignores them and says so in its props (its URL)
        $component->set('firstTries', '1');
        $component->set('brands', ['No Such Brand']);
        $html = $component->render()->toString();

        self::assertSame($solves, $this->solvesTile($html));
        self::assertStringNotContainsString('No Such Brand', $html);
    }

    public function testRelaxSolvesAreCountedAndExplained(): void
    {
        // A relax solve of PUZZLE_1000_02 next to PLAYER_REGULAR's timed solves of it
        $client = self::createClient();
        $this->seedRelaxSolve(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_1000_02);
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $html = $this->statistics($client, PlayerFixture::PLAYER_REGULAR)->render()->toString();

        // Timed / relax split under "Puzzles solved", the note under "Time puzzling"
        self::assertStringContainsString('data-testid="timed-relax-split"', $html);
        self::assertStringContainsString('1 relax', $html);
        self::assertStringContainsString('data-testid="time-relax-note"', $html);
    }

    /**
     * "relax only" and "1 relax" beside it said one thing twice; next to an average the count is news
     */
    public function testASizeSolvedOnlyRelaxSaysItOnce(): void
    {
        $client = self::createClient();
        $this->seedRelaxSolve(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_3000);
        $this->seedRelaxSolve(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_1000_02);
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->statistics($client, PlayerFixture::PLAYER_REGULAR);
        $component->set('showAll', true);
        $rows = [];
        $component->render()->crawler()->filter('.pstats-size:not(.pstats-size--head)')->each(static function (Crawler $row) use (&$rows): void {
            $rows[$row->filter('.pstats-size__pieces')->text()] = $row;
        });

        self::assertSame('relax only', $rows['3000 pcs']->filter('.pstats-size__best')->text());
        self::assertCount(0, $rows['3000 pcs']->filter('.pstats-size__phone-note'));
        self::assertStringEndsWith('1 relax', $rows['1000 pcs']->filter('.pstats-size__phone-note')->text());
        // Every row and the head keep the room of the longest size
        $rooms = $component->render()->crawler()->filter('.pstats-size > .pstats-size__room')->each(static fn (Crawler $room): string => (string) $room->attr('data-longest'));
        self::assertCount(count($rows) + 1, $rooms);
        self::assertSame(['3000 pcs'], array_values(array_unique($rooms)));
    }

    public function testPeriodSwitchAndStepper(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $now = TestClock::now();
        $component = $this->createLiveComponent('PlayerStatistics', [
            'playerId' => PlayerFixture::PLAYER_REGULAR,
            'year' => (int) $now->format('Y'),
            'month' => (int) $now->format('n'),
        ], $client);
        $component->setRouteLocale('en');

        $component->call('showPeriod', ['kind' => 'year']);
        self::assertStringContainsString('<span>' . $now->format('Y') . '</span>', $component->render()->toString());

        $component->call('step', ['direction' => -1]);
        self::assertStringContainsString('<span>' . ((int) $now->format('Y') - 1) . '</span>', $component->render()->toString());

        $component->call('showPeriod', ['kind' => 'all']);
        // All time reads from the first result's month: "Since August 2026"
        self::assertMatchesRegularExpression('~<span>Since [A-Z][a-z]+ \d{4}</span>~', $component->render()->toString());
    }

    /**
     * A period is calendar days: its last day ends at 23:59:59 of the server and stays that day in whatever zone Twig
     * writes its dates (config/packages/twig.php), east or west of the server
     */
    #[TestWith(['Europe/Prague'])]
    #[TestWith(['Pacific/Auckland'])]
    #[TestWith(['America/Los_Angeles'])]
    public function testThePeriodAndWhatItIsComparedWithKeepTheirDaysInEveryZone(string $zone): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        self::getContainer()->get(Environment::class)->getExtension(CoreExtension::class)->setTimezone($zone);
        $clock = $this->clock();
        self::assertInstanceOf(MockClock::class, $clock);

        self::assertSame(['October 2026', "vs 1–\u{2060}14\u{00A0}September"], $this->month($client));

        // The 1st of a month: one day against one day
        $this->seedRelaxSolve(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01, '2026-09-01 12:00:00');
        $this->seedRelaxSolve(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01, '2026-10-01 10:00:00');
        $clock->modify('2026-10-01 12:00:00');
        self::assertSame(['October 2026', 'vs 1 Sept 2026'], $this->month($client));
    }

    public function testAFilterMatchingNothingKeepsTheScopeSwitchAndOffersClearing(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);

        $component = $this->statistics($client, PlayerFixture::PLAYER_REGULAR);
        $before = $component->render()->toString();
        $chipsBefore = substr_count($before, 'data-testid="scope-');

        // No brand of that name: nothing matches
        $component->set('brands', ['No such brand']);
        $html = $component->render()->toString();

        self::assertSame(['No puzzle fits this filter', 'Clear all' => 'clearFiltersAndKind'], $this->emptyPlace($component));
        self::assertSame($chipsBefore, substr_count($html, 'data-testid="scope-'));
        self::assertCount(0, $component->render()->crawler()->filter('[data-testid="statistics-filters"] [data-live-action-param="clearFilters"]'), 'never two in view');
    }

    public function testAPeriodWithoutPuzzlesSaysSoWhateverIsChosen(): void
    {
        $client = self::createClient();
        TestingLogin::asPlayer($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->seedRelaxSolve(PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::PUZZLE_500_01, '2015-03-10 12:00:00');

        // One puzzle solved alone in March, none in a team: the kind leaves nothing, "Clear all" takes the kind back
        $component = $this->statistics($client, PlayerFixture::PLAYER_WITH_STRIPE);
        $component->call('selectMonth', ['year' => 2015, 'month' => 3])->call('selectScope', ['scope' => 'team']);
        self::assertSame(['No puzzle fits this filter', 'Clear all' => 'clearFiltersAndKind'], $this->emptyPlace($component));
        // A filter on top of the kind: one tap takes both
        $component->set('brands', ['No such brand'])->call('clearFiltersAndKind');
        self::assertSame(1, $this->solvesTile($component->render()->toString()));

        // Nothing at all in April: no filter is to blame for it
        $component->call('selectMonth', ['year' => 2015, 'month' => 4])->set('firstTries', '1');
        self::assertSame(['No puzzles in this period', 'Add a solve' => '/en/puzzle-add', 'Show all time' => 'showPeriod'], $this->emptyPlace($component));

        // Somebody else's: the sentence only
        $theirs = $this->statistics($client, PlayerFixture::PLAYER_REGULAR);
        $theirs->call('selectMonth', ['year' => 2015, 'month' => 4]);
        self::assertSame(['No puzzles in this period'], $this->emptyPlace($theirs));
    }

    /**
     * @return array<int|string, string> what the empty place says, and where each of its ways leads: an address or a live action
     */
    private function emptyPlace(TestLiveComponent $component): array
    {
        $place = $component->render()->crawler()->filter('[data-testid="statistics-empty"]');
        $says = [$place->filter('.nothing-here-title')->text()];

        foreach ($place->filter('a, button') as $way) {
            self::assertInstanceOf(\DOMElement::class, $way);
            $says[trim($way->textContent)] = $way->getAttribute('href') ?: $way->getAttribute('data-live-action-param');
        }

        return $says;
    }

    private function clock(): ClockInterface
    {
        return self::getContainer()->get(ClockInterface::class);
    }

    /**
     * @return array{string, string} the month's name in the picker and what its first number is compared with
     */
    private function month(KernelBrowser $client): array
    {
        $component = $this->createLiveComponent('PlayerStatistics', [
            'playerId' => PlayerFixture::PLAYER_REGULAR,
            'year' => 2026,
            'month' => 10,
        ], $client);
        $component->setRouteLocale('en');
        $page = $component->render()->crawler();
        $change = $page->filter('.numbers-change')->first()->text();

        return [$page->filter('[data-testid="period-picker"] span')->first()->text(), (string) strstr($change, 'vs ')];
    }

    private function statistics(KernelBrowser $client, string $playerId): TestLiveComponent
    {
        $component = $this->createLiveComponent('PlayerStatistics', [
            'playerId' => $playerId,
            'showAll' => true,
        ], $client);
        $component->setRouteLocale('en');

        return $component;
    }

    /**
     * @return list<string>
     */
    private function chosen(TestLiveComponent $component): array
    {
        return $component->render()->crawler()->filter('[data-testid="statistics-filters"] .filter-pill-words')->each(static fn (Crawler $words): string => trim($words->text()));
    }

    private function solvesTile(string $html): int
    {
        self::assertSame(1, preg_match('~data-testid="statistics-solves">([\d,]+)</dd>~', $html, $match));

        return (int) str_replace(',', '', $match[1]);
    }

    private function seedRelaxSolve(string $playerId, string $puzzleId, string $when = '-2 days'): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = $entityManager->find(Player::class, $playerId);
        $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
        self::assertNotNull($player);
        self::assertNotNull($puzzle);

        $now = TestClock::now()->modify($when);

        $entityManager->persist(new PuzzleSolvingTime(
            id: Uuid::uuid7(),
            secondsToSolve: null,
            player: $player,
            puzzle: $puzzle,
            trackedAt: $now,
            verified: false,
            team: null,
            finishedAt: $now,
            comment: null,
            finishedPuzzlePhoto: null,
            firstAttempt: false,
            unboxed: false,
        ));
        $entityManager->flush();
        $entityManager->clear();
    }
}
