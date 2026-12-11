<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultComments;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Statement budgets with FEED_COMMENTS on (docs/features/home-feed/phase-4-comments.md "Statement budget"): one
 * summaries statement per page of cards or result detail - never one per card - plus the opened attempt's thread for a
 * signed-in viewer; the opt-outs cost nothing (the viewer's flags ride on the profile). The flag-off numbers stay pinned
 * where they always were (HomeFeedActionsTest, ResultSocialQueryBudgetTest).
 */
final class ResultCommentsQueryBudgetTest extends WebTestCase
{
    use HomeFeedSeeding;
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;

    protected function setUp(): void
    {
        parent::setUp();
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', true);
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testHomeAddsOneSummariesStatementPerPage(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);

        $browser->request('GET', '/en/hub');
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        $this->assertQueryCountAtMost($browser, 4, 'Home with comments, guest');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/hub');
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        // HomeFeedActionsTest's 11 + the page's summaries
        $this->assertQueryCountAtMost($browser, 12, 'Home with comments, signed in');

        // With the viewer's applause opted out as well: nothing more (the flag rides on the profile)
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', true);
        self::getContainer()->get(\Doctrine\DBAL\Connection::class)->executeStatement('UPDATE player SET reactions_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub/feed');
        self::assertResponseIsSuccessful();
        // 7 (flag off) + the reactions counts (Share keeps them) + the summaries
        $this->assertQueryCountAtMost($browser, 9, 'a feed page with comments, applause opted out');
    }

    public function testResultDetailAddsTheSummariesAndTheThread(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        // Attempts + standing + the summaries of every attempt in one statement - a guest gets no thread
        $this->assertQueryCountAtMost($browser, 3, 'Result detail modal with comments, guest');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result/' . self::TIME, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('id="comments-' . self::TIME . '"', (string) $browser->getResponse()->getContent());
        // account, profile, attempts, standing, own fields, summaries, thread
        $this->assertQueryCountAtMost($browser, 8, 'Result detail modal with comments, signed in');
    }

    public function testTheNewRoutesStaySmall(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/hub');
        $this->startCountingQueries($browser);
        $browser->request('POST', '/en/result/' . self::TIME . '/comments', ['_token' => 'csrf-token', 'text' => 'Counted'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        // account, profile, gate, mute check, the handler's gate and author under the lock, insert, the shadow check,
        // the receivers' blocks, player and settings, the bell row's find and write, the answer's gate, summary and
        // thread, the author's read mark (find + write: 22 → 24 with the unread mark, phase-4-comments.md "Unread mark"),
        // the receiver's bell count after the commit (24 → 25, notifications.md "Live badge") - plus transaction control
        $this->assertQueryCountAtMost($browser, 25, 'the comment POST');

        $this->startCountingQueries($browser);
        $browser->request('POST', '/en/result/' . self::TIME . '/comments/seen', ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(204);
        // account, profile, the gate, the participant check (a commenter), player, result, the mark's find and write, the
        // two bell rows - plus transaction control
        // (pages: the unread mark rides in the summaries statement - every page budget above is unchanged)
        $this->assertQueryCountAtMost($browser, 11, 'the seen beacon');

        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result-comments/counts?ids=' . self::TIME . ',' . PuzzleSolvingTimeFixture::TIME_24);
        self::assertResponseIsSuccessful();
        $this->assertQueryCountAtMost($browser, 4, 'the counts endpoint');

        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/result/' . self::TIME . '/comments');
        self::assertResponseIsSuccessful();
        // account, profile, gate, summary, thread + the layout's two badges
        $this->assertQueryCountAtMost($browser, 7, 'the thread page');
    }
}
