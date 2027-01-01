<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultSocial;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Component\RecentActivity;
use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Query\GetResultReactions;
use SpeedPuzzling\Web\Tests\Controller\PlayerProfileRenderCharacterizationTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

/**
 * Applause and comments on the player profile (docs/features/home-feed/phase-3-reactions-share.md / phase-4-comments.md
 * "On the profile", Jan 2026-12-10): Recent activity's and Solved puzzles' rows get the compact
 * control of the result each row opens ("Everywhere", 2026-12-11); nothing for a viewer who hid both, never a player
 * id in the new markup, one statement per list for applause and one for comments - never one per row.
 */
final class ProfileSocialTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use QueryCountAssertions;

    // PLAYER_REGULAR's solo first attempt - among his latest results and in all of them
    private const string TIME = PuzzleSolvingTimeFixture::TIME_06;
    private const string PROFILE = PlayerFixture::PLAYER_REGULAR;
    private const string URL = '/en/player-profile/' . self::PROFILE;
    private const string RESULTS = '/en/player-results/' . self::PROFILE;
    private const string UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        // Solved yesterday, so the profile has it among its latest five; the other attempt on the puzzle today, it stays the
        // one the row on Results opens
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE puzzle_solving_time SET tracked_at = ' . TestClock::SQL_NOW . ', finished_at = ' . TestClock::SQL_NOW . " - INTERVAL '1 day' WHERE id = :time", ['time' => self::TIME]);
        $database->executeStatement(
            'UPDATE puzzle_solving_time SET finished_at = ' . TestClock::SQL_NOW . ' WHERE player_id = :player AND puzzle_id = :puzzle AND puzzling_type = \'solo\' AND id <> :time',
            ['player' => self::PROFILE, 'puzzle' => PuzzleFixture::PUZZLE_500_02, 'time' => self::TIME],
        );
        $this->seedApplauseAndComment();
    }

    public function testAnotherPlayerGetsTheFooterOnRecentActivityAndCountsOnSolvedPuzzles(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();

        $footer = $crawler->filter('#sc-activity-' . self::TIME);
        self::assertCount(1, $footer, 'The Recent activity row has no post footer');
        self::assertCount(1, $footer->children('[data-live-ignore]'));
        self::assertNotNull($footer->attr('data-row-link-ignore'));
        self::assertCount(1, $footer->filter('.rx-' . self::TIME . '.rx-sheet[data-controller="reactions"] button.rx-clap'), 'No applause toggle for another player\'s result');
        self::assertSame('1', trim($footer->filter('[data-rx-count="applause"]')->text()));
        self::assertSame('1', trim($footer->filter('.rc-entry-n-' . self::TIME)->text()));
        self::assertStringContainsString('focus=comments', (string) $footer->filter('a.post-comments')->attr('href'));
        self::assertSame('', trim($footer->filter('.rc-entry-unread-' . self::TIME)->text()), 'Neither owner nor commenter: never "new"');
        self::assertCount(0, $footer->filter('.post-edit'), 'Edit on somebody else\'s result');
        self::assertGreaterThan(1, $crawler->filter('[id^="sc-activity-"]')->count(), 'Only one footer - the statement budget would not catch one statement per row');

        $this->assertNoPlayerIdInTheNewMarkup($crawler);

        $crawler = $this->browser->request('GET', self::RESULTS);
        // Solved puzzles: every row the compact control of the result it opens - applause can be given at 0 too
        $rows = $crawler->filter('tr[id^="solved-solo-"]');
        self::assertGreaterThan(1, $rows->count());
        self::assertCount($rows->count(), $crawler->filter('tr[id^="solved-solo-"] .social-compact button.rx-clap'), 'A Solved puzzles row without the applause toggle');
        $row = $crawler->filter('tr#solved-solo-' . PuzzleFixture::PUZZLE_500_02);
        $linked = self::linkedTimeOf($row);
        $control = $row->filter('#sc-solved-solo-' . $linked);
        self::assertCount(1, $control, 'The control is not the one of the result the row opens');
        self::assertCount(1, $control->children('[data-live-ignore]'));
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
        $crawler = $this->browser->request('GET', self::RESULTS);
        $linked = self::linkedTimeOf($crawler->filter('tr#solved-solo-' . PuzzleFixture::PUZZLE_500_02));
        self::assertNotSame(self::TIME, $linked, 'The fixture changed: the row opens the first attempt');
        $this->seedApplauseAndComment($linked);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $control = $this->browser->request('GET', self::RESULTS)->filter('#sc-solved-solo-' . $linked);
        self::assertSame('1', trim($control->filter('[data-rx-count="applause"]')->text()));
        self::assertSame('1', trim($control->filter('.rc-entry-n-' . $linked)->text()));
        self::assertSame('', trim($control->filter('.rc-entry-unread-' . $linked)->text()));

        TestingLogin::asPlayer($this->browser, self::PROFILE);
        $control = $this->browser->request('GET', self::RESULTS)->filter('#sc-solved-solo-' . $linked);
        self::assertCount(0, $control->filter('button.rx-clap'), 'An applause toggle on the owner\'s own result');
        self::assertCount(1, $control->filter('.rx-clap.is-static'));
        self::assertSame('1 new', trim($control->filter('.rc-entry-unread-' . $linked)->text()));
        // The owner's own rows without applause or comments: nothing (no bare 💬 on your own results)
        self::assertCount(1, $this->browser->getCrawler()->filter('[id^="sc-solved-"]'));

        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $crawler = $this->browser->request('GET', self::RESULTS);
        $control = $crawler->filter('#sc-solved-solo-' . $linked);
        self::assertStringContainsString('return=' . self::RESULTS, (string) $control->filter('a.rx-clap')->attr('href'));
        self::assertSame('1', trim($control->filter('[data-rx-count="applause"]')->text()));
        self::assertCount(1, $crawler->filter('[id^="sc-solved-"]'), 'A guest sees the control only above 0');
        $this->assertNoPlayerIdInTheNewMarkup($crawler);
    }

    public function testTheOwnerGetsCountsAndGuestsASignIn(): void
    {
        TestingLogin::asPlayer($this->browser, self::PROFILE);
        $footer = $this->browser->request('GET', self::URL)->filter('#sc-activity-' . self::TIME);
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
        $footer = $crawler->filter('#sc-activity-' . self::TIME);
        $signIn = $footer->filter('a.rx-clap');
        self::assertCount(1, $signIn, 'A guest gets no sign-in on the hands');
        self::assertStringContainsString('return=/en/player-profile/' . self::PROFILE, (string) $signIn->attr('href'));
        self::assertCount(0, $footer->filter('.post-edit'));
        $this->assertNoPlayerIdInTheNewMarkup($crawler);
    }

    public function testOptedOutViewersSeeNeither(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET reactions_opted_out = true, comments_opted_out = true WHERE id = :id',
            ['id' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach ([self::URL, self::RESULTS] as $page) {
            $crawler = $this->browser->request('GET', $page);
            self::assertResponseIsSuccessful();
            // Somebody else's results and nothing to show: no footer at all, not an empty one
            self::assertCount(0, $crawler->filter('.post-footer, .rx-row, .post-comments, .social-compact'));
        }
    }

    /**
     * One counts statement and one comments statement per list - the profile's latest results and the page of all of
     * them - for a guest and a signed-in player alike: + 2 over the page without the controls (PlayerProfileQueryBudgetTest
     * pins the sums); none for a viewer who hid both
     */
    public function testEachListAddsOneStatementForApplauseAndOneForComments(): void
    {
        PlayerProfileRenderCharacterizationTest::ratingsWorld();

        // Results: one of them reads the logos of the brand filter (GetBrandLogos)
        foreach (['guest' => [null, 8 + 2, 8 + 2], 'signed-in other' => [PlayerFixture::PLAYER_WITH_FAVORITES, 14 + 2, 13 + 2]] as $who => [$viewerId, $profile, $results]) {
            self::assertSame([$profile, $results], [$this->measure(self::URL, $viewerId, 'sc-activity-'), $this->measure(self::RESULTS, $viewerId)], $who);
        }

        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET reactions_opted_out = true, comments_opted_out = true WHERE id = :id',
            ['id' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );
        self::assertSame([14, 13], [$this->measure(self::URL, PlayerFixture::PLAYER_WITH_FAVORITES), $this->measure(self::RESULTS, PlayerFixture::PLAYER_WITH_FAVORITES)], 'opted out of both');
    }

    /**
     * Both lists are Live Components: a re-render (and Solved puzzles' "Show more") draws the footer and the counts
     * again, and a guest's sign-in returns to the page - never to the component's endpoint
     */
    public function testALiveReRenderKeepsTheFooterAndTheCounts(): void
    {
        $recent = $this->createLiveComponent('RecentActivity', ['playerId' => self::PROFILE, 'limit' => RecentActivity::ON_PROFILE, 'isOnProfile' => true], $this->browser);
        $recent->setRouteLocale('en');
        $footer = (new Crawler($recent->refresh()->render()->toString()))->filter('#sc-activity-' . self::TIME);
        self::assertCount(1, $footer);
        self::assertCount(1, $footer->children('[data-live-ignore]'));
        self::assertStringContainsString('return=/en/player-profile/' . self::PROFILE, (string) $footer->filter('a.rx-clap')->attr('href'));

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $solved = $this->createLiveComponent('PlayerSolvedPuzzles', ['playerId' => self::PROFILE], $this->browser);
        $solved->setRouteLocale('en');
        $rendered = new Crawler($solved->call('showMore')->render()->toString());
        $rows = $rendered->filter('tr[id^="solved-solo-"]');
        self::assertGreaterThan(1, $rows->count());
        self::assertCount($rows->count(), $rendered->filter('tr[id^="solved-solo-"] .social-compact > [data-live-ignore] button.rx-clap'));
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

    private function measure(string $page, null|string $viewerId, string $footer = ''): int
    {
        self::ensureKernelShutdown();
        $this->browser = self::createClient();

        if ($viewerId !== null) {
            TestingLogin::asPlayer($this->browser, $viewerId);
        }

        $this->browser->request('GET', $page);
        $this->startCountingQueries($this->browser);
        $this->browser->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($footer, (string) $this->browser->getResponse()->getContent());

        return $this->queryCount($this->browser);
    }

    /**
     * The footers and the counts carry the result's time id and numbers - never a player's id. The one exception is the
     * page's own address in a guest's sign-in link (`return=/en/player-results/<id>`), which is the URL of the page
     */
    private function assertNoPlayerIdInTheNewMarkup(Crawler $crawler): void
    {
        $crawler->filter('.social-compact')->each(static function (Crawler $control): void {
            $timeId = substr((string) $control->attr('id'), -36);
            $html = str_replace(['return=' . self::URL, 'return=' . self::RESULTS], 'return=PAGE', $control->outerHtml());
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
