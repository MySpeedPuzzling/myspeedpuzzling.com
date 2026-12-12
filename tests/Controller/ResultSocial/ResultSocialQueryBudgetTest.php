<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultSocial;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Statement budgets of applause (docs/features/home-feed/phase-3-reactions-share.md "Statement budget"): the
 * reactions add one counts statement to a page of cards or a result detail, never one per card; the new routes stay
 * small.
 */
final class ResultSocialQueryBudgetTest extends WebTestCase
{
    use HomeFeedSeeding;
    use QueryCountAssertions;

    // PLAYER_WITH_FAVORITES's solo time
    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;

    public function testHomeAddsOneCountsStatementPerPage(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);

        // Guest (the fixture's finishes fold under "more" for a guest, the statement is still budgeted)
        $browser->request('GET', '/en/hub');
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        // + the page's comment summaries (one statement, ResultCommentsQueryBudgetTest)
        $this->assertQueryCountAtMost($browser, 4, 'Home with the feed and reactions, guest');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/hub');
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(1, substr_count((string) $browser->getResponse()->getContent(), 'class="rx-row '), 'Fewer than two reactions rows on Home - the budget would not catch one statement per card.');
        // HomeFeedActionsTest's 11 without applause and comments + the page's counts + its comment summaries + 2 since
        // 2026-12-11 (the Puzzled 2026 menu row's solve check, the Hub entry card's dismissed-hint lookup)
        $this->assertQueryCountAtMost($browser, 15, 'Home with the feed and reactions, signed in');

        // The first page of the feed endpoint: 7 without applause and comments (measured 2026-12-09), + the counts + the
        // comment summaries
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub/feed');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(1, substr_count((string) $browser->getResponse()->getContent(), 'class="rx-row '));
        $this->assertQueryCountAtMost($browser, 9, 'a feed page with reactions');
    }

    public function testResultDetailAddsOneCountsStatement(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        // Attempts (with the puzzle and the subject) + standing + the counts of every attempt in one statement + the
        // comment summaries in one
        $this->assertQueryCountAtMost($browser, 4, 'Result detail modal with reactions, guest');
    }

    /**
     * "Applauded by" (phase-3-reactions-share.md "Applauded by") rides on the counts statement: the result detail with
     * applause and the line costs what it cost before, signed in too
     */
    public function testApplaudedByCostsNoStatement(): void
    {
        $browser = self::createClient();
        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN] as $index => $playerId) {
            self::getContainer()->get(Connection::class)->executeStatement(
                "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at) VALUES (:id, :time, :player, 'applause', " . TestClock::SQL_NOW . ' - make_interval(mins => :ago))',
                ['id' => Uuid::uuid7()->toString(), 'time' => self::TIME, 'player' => $playerId, 'ago' => 60 - $index],
            );
        }

        $browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('rx-by-link', (string) $browser->getResponse()->getContent(), 'No "Applauded by" line - the budget would not catch it.');
        $this->assertQueryCountAtMost($browser, 4, 'Result detail modal with "Applauded by", guest');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('rx-by-link', (string) $browser->getResponse()->getContent());
        // Measured 2026-12-12 (the session, the result, the counts with the line, the comments) - the line itself is
        // pinned as + 0 just below
        $this->assertQueryCountAtMost($browser, 8, 'Result detail modal with "Applauded by", signed in');
        $withLine = $this->queryCount($browser);

        // The same viewer with applause hidden reads the counts without the line: the same number of statements
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET reactions_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('rx-by', (string) $browser->getResponse()->getContent());
        self::assertSame($this->queryCount($browser), $withLine, '"Applauded by" added a statement.');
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
        $this->assertQueryCountAtMost($browser, 7, 'who applauded, full page');

        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result-reactions/counts?ids=' . self::TIME . ',' . PuzzleSolvingTimeFixture::TIME_24);
        self::assertResponseIsSuccessful();
        $this->assertQueryCountAtMost($browser, 4, 'the counts endpoint');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/hub');
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result/' . self::TIME . '/share');
        self::assertResponseIsSuccessful();
        // Its own: account, profile, the result, its tracker's profile, the tracker's own privacy (the card's version),
        // the story gate, the card's facts + the layout's two badges + the Puzzled 2026 menu row
        $this->assertQueryCountAtMost($browser, 11, 'the share sheet');
    }
}
