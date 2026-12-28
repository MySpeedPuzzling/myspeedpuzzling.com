<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\HomeFeed;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A group card's rows carry their result's compact applause + comments control (Jan 2026-12-11, "Everywhere" in
 * docs/features/home-feed/phase-3-reactions-share.md: "I would do it everywhere i think, lets try it"): the toggle at 0
 * too for a signed-in viewer, counts only for the viewer's own row (nothing at 0) and for guests (only above 0), the
 * time id only in the markup, one statement each for the page or the opened group, nothing for a viewer who hid
 * both.
 */
final class HomeFeedGroupSocialTest extends WebTestCase
{
    use HomeFeedSeeding;
    use QueryCountAssertions;

    private const string UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';

    public function testEveryRowOfAPuzzleGroupCanBeApplauded(): void
    {
        $browser = self::createClient();
        [$fastest] = $this->seedGroup();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();

        $group = $crawler->filter('.hf-card-group');
        self::assertGreaterThan(0, $group->count(), 'No puzzle group - no test.');
        self::assertCount(3, $group->filter('.hf-compact'));
        self::assertCount(3, $group->filter('.hf-compact .social-compact[data-row-link-ignore] > [data-live-ignore] button.rx-clap'), 'A row of somebody else without the applause toggle');

        $control = $group->filter('#sc-feed-' . $fastest);
        self::assertCount(1, $control);
        self::assertSame('2', trim($control->filter('[data-rx-count="applause"]')->text()));
        self::assertSame('1', trim($control->filter('.rc-entry-n-' . $fastest)->text()));
        self::assertStringContainsString('focus=comments', (string) $control->filter('a.post-comments')->attr('href'));
        self::assertStringStartsWith('Applaud ', (string) $control->filter('button.rx-clap')->attr('aria-label'));
        // The toggle is the footer's: the react answer morphs every `.rx-<time>.rx-sheet` on the page, this one included
        self::assertCount(1, $control->filter('.rx-' . $fastest . '.rx-sheet[data-controller="reactions"]'));
        self::assertOnlyTheirTimeIds($group);
    }

    public function testYourOwnRowShowsCountsOnlyAndGuestsOnlyAboveZero(): void
    {
        $browser = self::createClient();
        [$fastest, $admins] = $this->seedGroup();

        // PLAYER_ADMIN is in the group and applauded the fastest
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $group = $browser->request('GET', '/en/hub')->filter('.hf-card-group');
        self::assertCount(0, $group->filter('#sc-feed-' . $admins), 'Your own row without applause or comments shows a control');
        self::assertSame('true', $group->filter('#sc-feed-' . $fastest . ' button.rx-clap')->attr('aria-pressed'));
        self::assertCount(2, $group->filter('.social-compact'));
        // "You" beside one's own name, and beside nobody else's
        self::assertCount(1, $group->filter('.label-pill--you'));
        self::assertSame('You', trim($group->filter('.hf-compact a[href="/en/player-profile/' . PlayerFixture::PLAYER_ADMIN . '"] + .label-pill--you')->text()));

        // The fastest's owner: counts only
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $control = $browser->request('GET', '/en/hub')->filter('#sc-feed-' . $fastest);
        self::assertCount(1, $control);
        self::assertCount(0, $control->filter('button.rx-clap'));
        self::assertCount(1, $control->filter('.rx-clap.is-static'));
        self::assertSame('1 new', trim($control->filter('.rc-entry-unread-' . $fastest)->text()));

        $browser->getCookieJar()->clear();
        $group = $browser->request('GET', '/en/hub')->filter('.hf-card-group');
        self::assertCount(1, $group->filter('.social-compact'), 'A guest sees the control only above 0');
        self::assertCount(0, $group->filter('.label-pill--you'));
        self::assertStringContainsString('return=/en/hub', (string) $group->filter('#sc-feed-' . $fastest . ' a.rx-clap')->attr('href'));
        self::assertOnlyTheirTimeIds($group);
    }

    /**
     * A group of 4+ loads its rows on open (hub_feed_group): the frame reads its own controls - one statement each
     * for applause and comments, none for a viewer who hid both; a guest's sign-in returns to Home, never to the frame's URL
     */
    public function testALazilyOpenedGroupReadsItsOwnControlsInTwoStatements(): void
    {
        $counts = [];
        $fastest = null;

        foreach ([true, false] as $hidden) {
            $browser = self::createClient();
            // Seeded once: the rows stay for the second client (one test transaction)
            $fastest ??= $this->seedGroup(extra: true)[0];
            $this->hideBoth($hidden);
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
            $content = (string) $browser->request('GET', '/en/hub')->html();
            self::assertSame(1, preg_match('~<turbo-frame [^>]*src="([^"]*/hub/feed/group\?[^"]*)"~', $content, $match), 'No group loading on open - no test.');
            $frameUrl = html_entity_decode($match[1]);

            $browser->request('GET', $frameUrl);
            $this->startCountingQueries($browser);
            $frame = $browser->request('GET', $frameUrl);
            self::assertResponseIsSuccessful();
            $counts[$hidden ? 'hidden' : 'shown'] = $this->queryCount($browser);

            if ($hidden === false) {
                self::assertCount(4, $frame->filter('.hf-compact .social-compact button.rx-clap'));
                self::assertSame('2', trim($frame->filter('#sc-feed-' . $fastest . ' [data-rx-count="applause"]')->text()));
                self::assertOnlyTheirTimeIds($frame);

                $browser->getCookieJar()->clear();
                $frame = $browser->request('GET', $frameUrl);
                self::assertStringContainsString('return=/en/hub', (string) $frame->filter('#sc-feed-' . $fastest . ' a.rx-clap')->attr('href'));
            } else {
                self::assertCount(0, $frame->filter('.social-compact, .rx-row, .post-comments'));
            }

            self::ensureKernelShutdown();
        }

        self::assertSame($counts['hidden'] + 2, $counts['shown'], 'The opened group reads applause and comments once each');
    }

    /**
     * A busy player's "×N" row (one puzzle solved several times, FeedCard::byPuzzle()): the control of its best time,
     * with that time's own counts - never the times summed (the react answer writes the one result's count)
     */
    public function testATimesRowCarriesTheControlOfItsBestTime(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $best = self::insertFeedTime($container, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01, 2000, 30);
        $slower = self::insertFeedTime($container, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01, 2400, 20);
        self::insertFeedTime($container, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_02, 2600, 10);
        self::backfillHomeFeed($container);
        $this->applaud($slower, PlayerFixture::PLAYER_ADMIN);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $browser->request('GET', '/en/hub');
        $row = $crawler->filter('.hf-compact')->reduce(static fn (Crawler $li): bool => $li->filter('.hf-compact-times-count')->count() > 0);
        self::assertCount(1, $row, 'No "×N" row - no test.');
        self::assertCount(1, $row->filter('#sc-feed-' . $best));
        self::assertCount(0, $row->filter('#sc-feed-' . $slower));
        self::assertSame('', trim($row->filter('[data-rx-count="applause"]')->text()), 'The slower time\'s applause is summed into the best one\'s');
    }

    /**
     * A session of one puzzle only is one finish with all its times: nothing to open, and the applause and comments of
     * its fastest time, read in the statements the page's finishes have anyway
     */
    public function testOnePuzzleFinishedAgainAndAgainIsOneRowWithItsTimes(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $times = [];

        foreach ([2400, 2000, 2600, 2800, 2700, 2900, 3000] as $index => $seconds) {
            $times[$seconds] = self::insertFeedTime($container, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01, $seconds, 40 - 5 * $index);
        }

        self::backfillHomeFeed($container);
        $this->applaud($times[2000], PlayerFixture::PLAYER_ADMIN);
        $this->applaud($times[2400], PlayerFixture::PLAYER_ADMIN);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $card = $browser->request('GET', '/en/hub')->filter('.hf-card-busy');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $card);
        self::assertCount(0, $card->filter('details, turbo-frame, .hf-thumbs'), 'There is something to open');
        self::assertStringEndsWith('×7', $card->filter('.hf-puzzle-name')->text());
        self::assertSame(['00:33:20', '00:40:00', '00:43:20', '00:45:00'], $card->filter('.hf-line-time')->each(static fn (Crawler $time): string => $time->text()));
        self::assertSame('+3', $card->filter('.hf-line-times-rest')->text());
        self::assertStringContainsString($times[2400], (string) $card->filter('.hf-line-time')->eq(1)->attr('href'));
        self::assertStringContainsString($times[2000], (string) $card->filter('.hf-card-link')->attr('href'));
        self::assertCount(1, $card->filter('.rx-row'));
        self::assertSame('1', $card->filter('.rx-' . $times[2000] . ' [data-rx-count="applause"]')->text());
        self::assertCount(1, $card->filter('.post-comments'));

        // A guest: the hands sign in; the player's own: counts only
        $browser->getCookieJar()->clear();
        self::assertStringContainsString('return=/en/hub', (string) $browser->request('GET', '/en/hub')->filter('.hf-card-busy a.rx-clap')->attr('href'));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertCount(0, $browser->request('GET', '/en/hub')->filter('.hf-card-busy button.rx-clap'));
    }

    public function testNothingForAViewerWhoHidBoth(): void
    {
        $browser = self::createClient();
        $this->seedGroup();
        $this->hideBoth(true);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('.hf-card-group')->count(), 'No puzzle group - no test.');
        self::assertCount(0, $crawler->filter('.social-compact, .hf-card-group .rx-row'));
    }

    private function hideBoth(bool $hidden): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET reactions_opted_out = :hidden, comments_opted_out = :hidden WHERE id = :id',
            ['hidden' => $hidden ? 'true' : 'false', 'id' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );
    }

    /**
     * Three finishes of one puzzle close together (a puzzle group), four with `$extra` (it then loads its rows on open);
     * the fastest gets 2 applause and a comment. Returns the fastest's and PLAYER_ADMIN's time ids.
     *
     * @return array{string, string}
     */
    private function seedGroup(bool $extra = false): array
    {
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        $fastest = self::insertFeedTime($container, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01, 2100, 20);
        $admins = self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, PuzzleFixture::PUZZLE_500_01, 2600, 15);
        self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::PUZZLE_500_01, 3000, 10);

        if ($extra) {
            // A second result of somebody else than the viewer: every row keeps its toggle
            self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, PuzzleFixture::PUZZLE_500_01, 3300, 5);
        }

        self::backfillHomeFeed($container);

        foreach ([PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE] as $player) {
            $this->applaud($fastest, $player);
        }

        $database->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, content, created_at) VALUES (:id, :time, :player, :content, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'time' => $fastest, 'player' => PlayerFixture::PLAYER_ADMIN, 'content' => 'Wow'],
        );

        return [$fastest, $admins];
    }

    private function applaud(string $timeId, string $playerId): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at) VALUES (:id, :time, :player, 'applause', " . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'time' => $timeId, 'player' => $playerId],
        );
    }

    /**
     * A control carries its result's time id - never a player's
     */
    private static function assertOnlyTheirTimeIds(Crawler $crawler): void
    {
        self::assertGreaterThan(0, $crawler->filter('.social-compact')->count());

        $crawler->filter('.social-compact')->each(static function (Crawler $control): void {
            $timeId = substr((string) $control->attr('id'), strlen('sc-feed-'));
            preg_match_all(self::UUID, $control->outerHtml(), $matches);

            foreach ($matches[0] as $uuid) {
                self::assertSame($timeId, strtolower($uuid), 'A control carries an id that is not its result\'s');
            }
        });
    }
}
