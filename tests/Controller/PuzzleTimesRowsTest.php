<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Services\RequestedKeptRows;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LeaderboardSeeding;
use SpeedPuzzling\Web\Tests\LiveComponentBrowserRequests;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\PuzzleTimesOnScreen;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\UnfinishedResultSeeding;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * One puzzle's times in steps (PUZZLE_TIMES_IN_STEPS, PuzzleTimesRowsController): a tap brings only its new rows, and together
 * they are the very list the page draws when it draws all of it.
 */
final class PuzzleTimesRowsTest extends WebTestCase
{
    use LeaderboardSeeding;
    use LiveComponentBrowserRequests;
    use OverridesFeatureFlagEnv;
    use UnfinishedResultSeeding;

    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_04;
    private const string PAGE = '/en/puzzle/' . self::PUZZLE;
    private const string ROWS = self::PAGE . '/times-rows/solo';
    private const string VIEWER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string STREAM = 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testEveryTapBringsItsRowsOnlyAndTogetherTheyAreTheWholeList(): void
    {
        // 450 others at 5010 ... 9500 s and the viewer, as fast as the 325th of them: the top 100, a gap, five rows around the viewer
        $this->seedSoloSolvers(self::PUZZLE, 450, secondsBetween: 10);
        $this->seedSoloTime(self::PUZZLE, self::VIEWER, 8250);
        $this->seedUnfinishedResult(PlayerFixture::PLAYER_ADMIN, self::PUZZLE, 555);
        TestingLogin::asPlayer($this->client, self::VIEWER);

        $wholeList = new PuzzleTimesOnScreen($this->times($this->browserLiveRequest($this->client, $this->times($this->openPage('nobody')), 'showAll')))->rows();
        self::assertCount(451 + 2, $wholeList, 'Everybody, the heading of the unfinished ones and the one of them');

        $opened = $this->times($this->openPage('everybody'));
        self::assertCount(0, $opened->filter('[data-live-action-param="showMore"], [data-live-action-param="revealGap"], [data-live-action-param="showAll"]'));
        $screen = new PuzzleTimesOnScreen($opened);
        $own = $this->ownPosition($screen);
        self::assertCount(105, $screen->rows());
        self::assertNull($screen->keptRows());
        self::assertSame(['Show ranks 101–150', '⋯ 222 more of 451', 'Show ranks 273–322', 'Show 100 more', '105 of 451', 'Show all'], $screen->controls());

        // From the top rows down
        $before = $screen->rowIds();
        $screen->tap($this->client, 'down');
        self::assertCount(155, $screen->rows());
        self::assertSame($screen->rowIds()[100], $screen->announced('focus'));
        self::assertStringContainsString('101', (string) $screen->announced('announce'));
        self::assertSame(['Show ranks 151–200', '⋯ 172 more of 451', 'Show ranks 273–322', 'Show 100 more', '155 of 451', 'Show all'], $screen->controls());

        // From the viewer up: the row they come to first is the one furthest up
        $screen->tap($this->client, 'up');
        self::assertCount(205, $screen->rows());
        self::assertSame($screen->rowIds()[150], $screen->announced('focus'));
        self::assertSame(['Show ranks 151–200', '⋯ 122 more of 451', 'Show ranks 223–272', 'Show 100 more', '205 of 451', 'Show all'], $screen->controls());

        // Under the list, the gap stays
        $screen->tap($this->client, 'more');
        self::assertCount(305, $screen->rows());
        self::assertSame(['Show 24 more', '305 of 451', 'Show all'], array_slice($screen->controls(), 3));
        self::assertSame([], array_diff($before, $screen->rowIds()));

        // The unfinished ones end the list
        self::assertStringNotContainsString('data-testid="unfinished-row"', $screen->answers);
        $screen->tap($this->client, 'more');
        self::assertStringContainsString('data-testid="unfinished-row"', $screen->answers);
        self::assertCount(3, $screen->controls());

        $screen->tap($this->client, 'down');
        $screen->tap($this->client, 'down');
        $screen->tap($this->client, 'down');
        self::assertSame([], $screen->controls());
        self::assertSame($wholeList, $screen->rows());
        self::assertSame($own, $this->ownPosition($screen));
    }

    public function testShowAllBringsTheGapAndTheEndAtOnceAndOnlyUpToItsLimit(): void
    {
        $this->seedSoloSolvers(self::PUZZLE, 450, secondsBetween: 10);
        $this->seedSoloTime(self::PUZZLE, self::VIEWER, 8255);
        TestingLogin::asPlayer($this->client, self::VIEWER);

        $screen = new PuzzleTimesOnScreen($this->times($this->openPage('everybody')));
        $screen->tap($this->client, 'all');
        self::assertSame(range(1, 451), $screen->ranks());
        self::assertSame([], $screen->controls());

        foreach ([['total' => 501], ['total' => 451, 'step' => 'most'], ['total' => 451, 'list' => '"><b>']] as $wrong) {
            $this->client->request('GET', self::ROWS, $wrong + ['step' => 'all', 'list' => '0000abcd'], server: ['HTTP_ACCEPT' => self::STREAM]);
            self::assertResponseStatusCodeSame(404);
        }
    }

    public function testBackHoldsTheRowsOfTheTaps(): void
    {
        $this->seedSoloSolvers(self::PUZZLE, 450, secondsBetween: 10);
        $this->seedSoloTime(self::PUZZLE, self::VIEWER, 8255);
        TestingLogin::asPlayer($this->client, self::VIEWER);

        $screen = new PuzzleTimesOnScreen($this->times($this->openPage('everybody')));
        $screen->tap($this->client, 'up');
        $kept = (string) $screen->keptRows();
        self::assertNotSame('', $kept);

        $this->client->request('GET', self::PAGE, server: ['HTTP_' . str_replace('-', '_', strtoupper(RequestedKeptRows::HEADER)) => rawurlencode('[' . $kept . ']')]);
        $page = (string) $this->client->getResponse()->getContent();
        $back = new PuzzleTimesOnScreen($this->times(new Crawler($page, 'http://localhost/')));
        self::assertSame($screen->rowIds(), $back->rowIds());
        self::assertSame($screen->controls(), $back->controls());
        self::assertSame($kept, $back->keptRows());

        // The tap after it goes on from there
        $back->tap($this->client, 'up');
        self::assertCount(205, $back->rowIds());

        // The tab that is open leaves the list alone (the script goes by the mark), the other chart starts from its top
        $page = $this->times(new Crawler($page, 'http://localhost/'));
        $body = static fn (Crawler $times): null|string => $times->filter('#puzzle-times > tbody')->attr('id');
        $again = $this->browserLiveRequest($this->client, $page, 'changeResultsCategory', args: ['category' => 'solo']);
        self::assertSame($body($page), $body($again));
        $chart = $this->browserLiveRequest($this->client, $page, 'changeChartView', args: ['view' => 'ranking']);
        self::assertNotSame($body($page), $body($chart));
        self::assertCount(105, new PuzzleTimesOnScreen($chart)->rowIds());
    }

    /**
     * The members' filters go with every tap, and are nobody else's
     */
    public function testTheFiltersOfTheListHoldForItsRows(): void
    {
        $firstTries = $this->seedSoloSolvers(self::PUZZLE, 260, firstAttempt: true, secondsBetween: 10);
        $this->seedSoloTime(self::PUZZLE, PlayerFixture::PLAYER_REGULAR, 6005);
        $this->overrideFeatureFlagEnvValue('PUZZLE_TIMES_IN_STEPS', 'everybody');
        TestingLogin::asPlayer($this->client, self::VIEWER);

        $page = $this->times($this->client->request('GET', self::PAGE . '?first_try=1'));
        $screen = new PuzzleTimesOnScreen($page);
        $screen->tap($this->client, 'more');
        $screen->tap($this->client, 'more');
        self::assertSame(array_map(static fn (string $id): string => 'leaderboard-row-' . $id, $firstTries), $screen->rowIds());

        // The address of the list alone leads to the page with the same filter
        $this->client->request('GET', self::ROWS . '?first_try=1&step=more');
        self::assertResponseRedirects(self::PAGE . '?first_try=1');

        foreach ([PlayerFixture::PLAYER_REGULAR, null] as $noMember) {
            self::ensureKernelShutdown();
            $this->client = self::createClient();

            if ($noMember !== null) {
                TestingLogin::asPlayer($this->client, $noMember);
            }

            $this->client->request('GET', self::ROWS, ['first_try' => 1, 'step' => 'more', 'limit' => 90, 'total' => 261, 'list' => '0000abcd'], server: ['HTTP_ACCEPT' => self::STREAM]);
            self::assertResponseIsSuccessful();
            self::assertStringContainsString('id="leaderboard-row-' . PlayerFixture::PLAYER_REGULAR . '"', (string) $this->client->getResponse()->getContent(), 'No member: everybody, the filter is dropped');
        }
    }

    /**
     * Somebody new above shifts every place by one: the row that comes a second time is not shown twice, nobody is left out
     */
    public function testAListThatChangedMeanwhileShowsNobodyTwice(): void
    {
        $this->seedSoloSolvers(self::PUZZLE, 230, secondsBetween: 10);
        $this->overrideFeatureFlagEnvValue('PUZZLE_TIMES_IN_STEPS', 'everybody');
        $screen = new PuzzleTimesOnScreen($this->times($this->client->request('GET', self::PAGE)));
        $this->seedSoloTime(self::PUZZLE, PlayerFixture::PLAYER_REGULAR, 4000);

        $screen->tap($this->client, 'more');
        self::assertCount(199, $screen->rowIds());
        self::assertSame(['Show 31 more', '200 of 231'], $screen->controls());
        self::assertStringContainsString('no-store, private', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $screen->tap($this->client, 'more');
        self::assertCount(230, array_unique($screen->rowIds()));

        // Nothing is left
        $this->client->request('GET', self::ROWS, ['step' => 'more', 'limit' => 231, 'total' => 231, 'list' => '0000abcd'], server: ['HTTP_ACCEPT' => self::STREAM]);
        self::assertResponseStatusCodeSame(204);
    }

    /**
     * Another list, or the other chart, has ids of its own: rows on their way to the old one find no place
     */
    public function testAnotherListAndAnotherChartHaveIdsOfTheirOwn(): void
    {
        $this->seedSoloSolvers(self::PUZZLE, 230, firstAttempt: true, secondsBetween: 10);
        TestingLogin::asPlayer($this->client, self::VIEWER);

        $opened = $this->times($this->openPage('everybody'));
        $body = static fn (Crawler $times): string => (string) $times->filter('#puzzle-times > tbody[id]')->attr('id');
        $filtered = $this->browserLiveRequest($this->client, $opened, updated: ['onlyFirstTries' => true]);
        $chart = $this->browserLiveRequest($this->client, $opened, 'changeChartView', args: ['view' => 'ranking']);

        self::assertCount(3, array_unique([$body($opened), $body($filtered), $body($chart)]));
        self::assertCount(1, $opened->filter('[data-times-board-box] #puzzle-times[data-controller="times-board"]'));
    }

    public function testEverybodyHasItUntilTheSwitchIsClosed(): void
    {
        $this->seedSoloSolvers(self::PUZZLE, 120, secondsBetween: 10);
        $page = $this->client->request('GET', self::PAGE);
        self::assertCount(0, $page->filter('[data-live-action-param="showMore"]'));
        self::assertCount(1, $page->filter('form[data-turbo-stream] button[type="submit"][value="more"]'));

        $page = $this->openPage('nobody');
        self::assertCount(1, $page->filter('[data-live-action-param="showMore"]'));
        self::assertCount(0, $page->filter('form[data-turbo-stream] button[type="submit"][value="more"]'));
    }

    private function openPage(string $audience): Crawler
    {
        $this->overrideFeatureFlagEnvValue('PUZZLE_TIMES_IN_STEPS', $audience);
        $page = $this->client->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        return $page;
    }

    private function times(Crawler $page): Crawler
    {
        $times = $page->filter('[data-live-name-value="PuzzleTimes"]');
        self::assertCount(1, $times);

        return $times;
    }

    private function ownPosition(PuzzleTimesOnScreen $screen): int
    {
        $position = array_search('leaderboard-row-' . self::VIEWER, $screen->rowIds(), true);
        self::assertIsInt($position);

        return $screen->ranks()[$position];
    }
}
