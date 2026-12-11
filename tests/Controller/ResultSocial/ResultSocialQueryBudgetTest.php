<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultSocial;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Statement budgets with FEED_REACTIONS on (docs/features/home-feed/phase-3-reactions-share.md "Statement budget"):
 * the reactions add one counts statement to a page of cards or a result detail, never one per card; the new routes
 * stay small. The flag-off numbers are pinned where they always were (HomeFeedActionsTest, PuzzleResultDetailControllerTest).
 */
final class ResultSocialQueryBudgetTest extends WebTestCase
{
    use HomeFeedSeeding;
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    // PLAYER_WITH_FAVORITES's solo time
    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;

    protected function setUp(): void
    {
        parent::setUp();
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', true);
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testHomeAddsOneCountsStatementPerPage(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);

        // Guest (the fixture's finishes fold under "more" for a guest, the statement is still budgeted)
        $browser->request('GET', '/en/hub');
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        $this->assertQueryCountAtMost($browser, 3, 'Home with the feed and reactions, guest');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/hub');
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(1, substr_count((string) $browser->getResponse()->getContent(), 'class="rx-row '), 'Fewer than two reactions rows on Home - the budget would not catch one statement per card.');
        // HomeFeedActionsTest's 11 + the page's counts
        $this->assertQueryCountAtMost($browser, 12, 'Home with the feed and reactions, signed in');

        // The first page of the feed endpoint: 7 with FEED_REACTIONS off (measured 2026-12-09), + the counts
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub/feed');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(1, substr_count((string) $browser->getResponse()->getContent(), 'class="rx-row '));
        $this->assertQueryCountAtMost($browser, 8, 'a feed page with reactions');
    }

    public function testResultDetailAddsOneCountsStatement(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        // Attempts (with the puzzle and the subject) + standing + the counts of every attempt in one statement
        $this->assertQueryCountAtMost($browser, 3, 'Result detail modal with reactions, guest');
    }

    public function testTheNewRoutesStaySmall(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::getContainer()->get('limiter.reaction_notify_per_reactor')->create(strtolower(PlayerFixture::PLAYER_REGULAR) . '|' . self::TIME)->reset();

        $browser->request('GET', '/en/hub');
        $this->startCountingQueries($browser);
        $browser->request('POST', '/en/result/' . self::TIME . '/react', ['_token' => 'csrf-token', 'kind' => 'applause', 'on' => '1'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        // 15 statements + 6 of transaction control (the doctrine_transaction middleware, two savepoints): the session's
        // account and profile, the gate's reactable read and its re-check under the lock in the handler, the reaction,
        // the receiver's player, blocks and settings, the bell row's find and write, the receiver's bell count after the
        // commit (notifications.md "Live badge") and the answer's fresh counts
        $this->assertQueryCountAtMost($browser, 21, 'the react POST');

        // As the site modal / the apps' sheet opens it: the session's account and profile, the reactable result, the
        // applauders in one statement
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result/' . self::TIME . '/applause', server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        $this->assertQueryCountAtMost($browser, 4, 'who applauded, modal');

        // The full page adds the layout's two badges (messages, bell)
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result/' . self::TIME . '/applause');
        self::assertResponseIsSuccessful();
        $this->assertQueryCountAtMost($browser, 6, 'who applauded, full page');

        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result-reactions/counts?ids=' . self::TIME . ',' . PuzzleSolvingTimeFixture::TIME_24);
        self::assertResponseIsSuccessful();
        $this->assertQueryCountAtMost($browser, 4, 'the counts endpoint');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/hub');
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result/' . self::TIME . '/share');
        self::assertResponseIsSuccessful();
        // 5 of its own (account, profile, result, owner, the card's facts) + the layout's two badges
        $this->assertQueryCountAtMost($browser, 7, 'the share page');
    }
}
