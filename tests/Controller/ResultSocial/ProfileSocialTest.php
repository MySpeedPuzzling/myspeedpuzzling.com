<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultSocial;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Query\GetResultReactions;
use SpeedPuzzling\Web\Tests\Controller\PlayerProfileRenderCharacterizationTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * Applause and comments on the player profile (docs/features/home-feed/phase-3-reactions-share.md / phase-4-comments.md
 * "On the profile", Jan 2026-12-10): Recent activity's rows get the feed post's footer, Solved puzzles' rows the compact
 * control of the result each row opens ("Everywhere", 2026-12-11); nothing while the features are hidden, never a player
 * id in the new markup, one statement per list for applause and one for comments - never one per row.
 */
final class ProfileSocialTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    // PLAYER_REGULAR's solo first attempt - in his Recent activity and his Solved puzzles
    private const string TIME = PuzzleSolvingTimeFixture::TIME_06;
    private const string PROFILE = PlayerFixture::PLAYER_REGULAR;
    private const string URL = '/en/player-profile/' . self::PROFILE;
    private const string UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', true);
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', true);
        $this->browser = self::createClient();
        $this->seedApplauseAndComment();
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testAnotherPlayerGetsTheFooterOnRecentActivityAndCountsOnSolvedPuzzles(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();

        $footer = $crawler->filter('#ra-social-' . self::TIME);
        self::assertCount(1, $footer, 'The Recent activity row has no post footer');
        self::assertNotNull($footer->attr('data-live-ignore'));
        self::assertNotNull($footer->attr('data-row-link-ignore'));
        self::assertCount(1, $footer->filter('.rx-' . self::TIME . '.rx-sheet[data-controller="reactions"] button.rx-clap'), 'No applause toggle for another player\'s result');
        self::assertSame('1', trim($footer->filter('[data-rx-count="applause"]')->text()));
        self::assertSame('1', trim($footer->filter('.rc-entry-n-' . self::TIME)->text()));
        self::assertStringContainsString('focus=comments', (string) $footer->filter('a.post-comments')->attr('href'));
        self::assertSame('', trim($footer->filter('.rc-entry-unread-' . self::TIME)->text()), 'Neither owner nor commenter: never "new"');
        self::assertCount(0, $footer->filter('.post-edit'), 'Edit on somebody else\'s result');
        self::assertGreaterThan(1, $crawler->filter('.ra-post-footer')->count(), 'Only one footer - the statement budget would not catch one statement per row');

        // Solved puzzles: every row the compact control of the result it opens - applause can be given at 0 too
        $rows = $crawler->filter('tr[id^="solved-solo-"]');
        self::assertGreaterThan(1, $rows->count());
        self::assertCount($rows->count(), $crawler->filter('tr[id^="solved-solo-"] .social-compact button.rx-clap'), 'A Solved puzzles row without the applause toggle');
        $row = $crawler->filter('tr#solved-solo-' . PuzzleFixture::PUZZLE_500_02);
        $linked = self::linkedTimeOf($row);
        $control = $row->filter('#sc-solved-solo-' . $linked);
        self::assertCount(1, $control, 'The control is not the one of the result the row opens');
        self::assertNotNull($control->attr('data-live-ignore'));
        self::assertNotNull($control->attr('data-row-link-ignore'));
        self::assertSame('', trim($control->filter('[data-rx-count="applause"]')->text()), 'The row\'s result has no applause - the count of another attempt is not summed in');
        self::assertStringContainsString('focus=comments', (string) $control->filter('a.post-comments')->attr('href'));
        self::assertCount(0, $crawler->filter('[id^="solved-"] .post-footer'));

        $this->assertNoPlayerIdInTheNewMarkup($crawler);
    }

    /**
     * Applause and a comment on the result a Solved puzzles row opens: its control counts them, and a guest sees the
     * counts with the hands signing in; the owner gets counts only
     */
    public function testSolvedPuzzlesCountsTheRowsOwnResult(): void
    {
        $crawler = $this->browser->request('GET', self::URL);
        $linked = self::linkedTimeOf($crawler->filter('tr#solved-solo-' . PuzzleFixture::PUZZLE_500_02));
        self::assertNotSame(self::TIME, $linked, 'The fixture changed: the row opens the first attempt');
        $this->seedApplauseAndComment($linked);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $control = $this->browser->request('GET', self::URL)->filter('#sc-solved-solo-' . $linked);
        self::assertSame('1', trim($control->filter('[data-rx-count="applause"]')->text()));
        self::assertSame('1', trim($control->filter('.rc-entry-n-' . $linked)->text()));
        self::assertSame('', trim($control->filter('.rc-entry-unread-' . $linked)->text()));

        TestingLogin::asPlayer($this->browser, self::PROFILE);
        $control = $this->browser->request('GET', self::URL)->filter('#sc-solved-solo-' . $linked);
        self::assertCount(0, $control->filter('button.rx-clap'), 'An applause toggle on the owner\'s own result');
        self::assertCount(1, $control->filter('.rx-clap.is-static'));
        self::assertSame('1 new', trim($control->filter('.rc-entry-unread-' . $linked)->text()));
        // The owner's own rows without applause or comments: nothing (no bare 💬 on your own results)
        self::assertCount(1, $this->browser->getCrawler()->filter('[id^="sc-solved-"]'));

        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $crawler = $this->browser->request('GET', self::URL);
        $control = $crawler->filter('#sc-solved-solo-' . $linked);
        self::assertStringContainsString('return=/en/player-profile/' . self::PROFILE, (string) $control->filter('a.rx-clap')->attr('href'));
        self::assertSame('1', trim($control->filter('[data-rx-count="applause"]')->text()));
        self::assertCount(1, $crawler->filter('[id^="sc-solved-"]'), 'A guest sees the control only above 0');
        $this->assertNoPlayerIdInTheNewMarkup($crawler);
    }

    public function testTheOwnerGetsCountsAndGuestsASignIn(): void
    {
        TestingLogin::asPlayer($this->browser, self::PROFILE);
        $footer = $this->browser->request('GET', self::URL)->filter('#ra-social-' . self::TIME);
        self::assertCount(1, $footer);
        self::assertCount(0, $footer->filter('button.rx-clap'), 'An applause toggle on the owner\'s own result');
        self::assertCount(1, $footer->filter('.rx-clap.is-static'));
        self::assertCount(0, $footer->filter('.post-edit'), 'Edit stays in the row\'s ⋯ only');
        // The owner has not read the comment yet: "1 new" beside the count (phase-4-comments.md "Unread mark")
        self::assertSame('1 new', trim($footer->filter('.rc-entry-unread-' . self::TIME)->text()));
        self::assertSame('Comments, 1, 1 new', $footer->filter('a.post-comments')->attr('aria-label'));

        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $crawler = $this->browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        $footer = $crawler->filter('#ra-social-' . self::TIME);
        $signIn = $footer->filter('a.rx-clap');
        self::assertCount(1, $signIn, 'A guest gets no sign-in on the hands');
        self::assertStringContainsString('return=/en/player-profile/' . self::PROFILE, (string) $signIn->attr('href'));
        self::assertCount(0, $footer->filter('.post-edit'));
        // Solved puzzles: nothing on the rows - for a guest the control shows only above 0, and the applause is on an
        // attempt no row opens
        self::assertCount(0, $crawler->filter('[id^="sc-solved-"]'));
        $this->assertNoPlayerIdInTheNewMarkup($crawler);
    }

    public function testOptedOutViewersSeeNeitherAndFlagsOffChangeNothing(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET reactions_opted_out = true, comments_opted_out = true WHERE id = :id',
            ['id' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        // Somebody else's results and nothing to show: no footer at all, not an empty one
        self::assertCount(0, $crawler->filter('.ra-post-footer, .post-footer, .rx-row, .post-comments, .social-compact'));

        $this->overrideFeatureFlagEnv('FEED_REACTIONS', false);
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', false);
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $content = (string) $this->browser->request('GET', self::URL)->html();
        self::assertStringNotContainsString('ra-post-footer', $content);
        self::assertStringNotContainsString('post-footer', $content);
        self::assertStringNotContainsString('social-compact', $content);
        self::assertStringNotContainsString('rx-row', $content);
    }

    /**
     * One counts statement and one comments statement per list - Recent activity (the footer) and Solved puzzles (the
     * compact control) - for a guest and a signed-in player alike: + 4 over the page with both flags off (those numbers are
     * PlayerProfileQueryBudgetTest's pins: guest 14, signed-in other 19); + 1 for a viewer who hid both (Recent activity
     * still asks which of its results may be applauded - the feed's footer does the same)
     */
    public function testEachListAddsOneStatementForApplauseAndOneForComments(): void
    {
        PlayerProfileRenderCharacterizationTest::ratingsWorld();

        foreach (['guest' => [null, 14], 'signed-in other' => [PlayerFixture::PLAYER_WITH_FAVORITES, 19]] as $who => [$viewerId, $flagsOff]) {
            self::assertSame($flagsOff, $this->measure($viewerId, false), $who . ', flags off');
            self::assertSame($flagsOff + 4, $this->measure($viewerId, true), $who . ', flags on');
        }

        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET reactions_opted_out = true, comments_opted_out = true WHERE id = :id',
            ['id' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );
        self::assertSame(19 + 1, $this->measure(PlayerFixture::PLAYER_WITH_FAVORITES, true, footers: false), 'opted out of both');
    }

    /**
     * Both lists are Live Components: a re-render (and Solved puzzles' "Show more") draws the footer and the counts
     * again, and a guest's sign-in returns to the profile - never to the component's endpoint
     */
    public function testALiveReRenderKeepsTheFooterAndTheCounts(): void
    {
        $recent = $this->createLiveComponent('RecentActivity', ['playerId' => self::PROFILE, 'limit' => 20, 'showLimit' => 3, 'isOnProfile' => true], $this->browser);
        $recent->setRouteLocale('en');
        $footer = (new Crawler($recent->refresh()->render()->toString()))->filter('#ra-social-' . self::TIME);
        self::assertCount(1, $footer);
        self::assertNotNull($footer->attr('data-live-ignore'));
        self::assertStringContainsString('return=/en/player-profile/' . self::PROFILE, (string) $footer->filter('a.rx-clap')->attr('href'));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $solved = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => self::PROFILE], $this->browser);
        $solved->setRouteLocale('en');
        $rendered = new Crawler($solved->call('showMore')->render()->toString());
        $rows = $rendered->filter('tr[id^="solved-solo-"]');
        self::assertGreaterThan(1, $rows->count());
        self::assertCount($rows->count(), $rendered->filter('tr[id^="solved-solo-"] .social-compact[data-live-ignore] button.rx-clap'));
        $control = $rendered->filter('#sc-solved-solo-' . self::linkedTimeOf($rendered->filter('tr#solved-solo-' . PuzzleFixture::PUZZLE_500_02)));
        self::assertCount(1, $control);
        self::assertStringNotContainsString('_components', (string) $control->filter('a.post-comments')->attr('href'));
    }

    /**
     * "Show more" grows Solved puzzles by 50 rows at a time: the lists' comment summaries have no id cap (the counts
     * endpoint's summariesFor() keeps its 60)
     */
    public function testTheCommentCountsHaveNoIdCap(): void
    {
        /** @var list<string> $ids */
        $ids = self::getContainer()->get(Connection::class)->fetchFirstColumn('SELECT id::text FROM puzzle_solving_time WHERE id <> :time ORDER BY id LIMIT 80', ['time' => self::TIME]);
        self::assertGreaterThan(GetResultComments::MAX_IDS, count($ids));
        $ids[] = self::TIME;

        $comments = self::getContainer()->get(GetResultComments::class);
        self::assertSame(1, ($comments->summariesFor($ids, PlayerFixture::PLAYER_WITH_STRIPE, false, null)[self::TIME] ?? null)?->count);
        self::assertArrayNotHasKey(self::TIME, $comments->summariesFor($ids, PlayerFixture::PLAYER_WITH_STRIPE, false), 'The capped read keeps its cap');
        self::assertSame(1, (self::getContainer()->get(GetResultReactions::class)->countsFor($ids, null)[self::TIME] ?? null)?->applause);
    }

    private function measure(null|string $viewerId, bool $flags, bool $footers = true): int
    {
        $this->overrideFeatureFlagEnv('FEED_REACTIONS', $flags);
        $this->overrideFeatureFlagEnv('FEED_COMMENTS', $flags);
        self::ensureKernelShutdown();
        $this->browser = self::createClient();

        if ($viewerId !== null) {
            TestingLogin::asPlayer($this->browser, $viewerId);
        }

        $this->browser->request('GET', self::URL);
        $this->startCountingQueries($this->browser);
        $this->browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();

        if ($flags && $footers) {
            self::assertStringContainsString('ra-post-footer', (string) $this->browser->getResponse()->getContent());
        }

        return $this->queryCount($this->browser);
    }

    /**
     * The footers and the counts carry the result's time id and numbers - never a player's id. The one exception is the
     * page's own address in a guest's sign-in link (`return=/en/player-profile/<id>`), which is the URL of the page
     */
    private function assertNoPlayerIdInTheNewMarkup(Crawler $crawler): void
    {
        $crawler->filter('.ra-post-footer')->each(static function (Crawler $footer): void {
            $timeId = substr((string) $footer->attr('id'), strlen('ra-social-'));
            $html = str_replace('return=/en/player-profile/' . self::PROFILE, 'return=/en/player-profile/PROFILE', $footer->outerHtml());
            preg_match_all(self::UUID, $html, $matches);

            foreach ($matches[0] as $uuid) {
                self::assertSame($timeId, strtolower($uuid), 'A footer carries an id that is not its result\'s');
            }
        });

        $crawler->filter('.social-compact')->each(static function (Crawler $control): void {
            $timeId = substr((string) $control->attr('id'), strlen('sc-solved-solo-'));
            $html = str_replace('return=/en/player-profile/' . self::PROFILE, 'return=/en/player-profile/PROFILE', $control->outerHtml());
            preg_match_all(self::UUID, $html, $matches);

            foreach ($matches[0] as $uuid) {
                self::assertSame($timeId, strtolower($uuid), 'A compact control carries an id that is not its result\'s');
            }
        });
    }

    /**
     * The result a Solved puzzles row opens (its time link)
     */
    private static function linkedTimeOf(Crawler $row): string
    {
        self::assertCount(1, $row);
        self::assertSame(1, preg_match(self::UUID, (string) $row->filter('a.ps-time-value')->attr('href'), $match));

        return strtolower($match[0]);
    }

    private function seedApplauseAndComment(string $timeId = self::TIME): void
    {
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at) VALUES (:id, :time, :player, 'applause', " . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'time' => $timeId, 'player' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );
        $connection->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (:id, :time, :player, :content, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'time' => $timeId, 'player' => PlayerFixture::PLAYER_WITH_FAVORITES, 'content' => 'Nice one'],
        );
    }
}
