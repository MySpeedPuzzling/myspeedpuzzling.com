<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The MSP Rating card (docs/features/msp-rating-history.md): the puzzler card's frame on the ladder, a noindex page of
 * its own, the profile's lazy block - and only for a player on the ladder, a global ranking (private players never,
 * the allow list included).
 */
final class MspRatingCardControllerTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string FRAME = 'player-card';
    private const string PROFILE_FRAME = 'msp-rating-history';

    public function testAFrameRequestAnswersTheCardWithItsStory(): void
    {
        $browser = $this->browser();
        $this->rateWithHistory(PlayerFixture::PLAYER_REGULAR);
        $this->rateWithHistory(PlayerFixture::PLAYER_ADMIN, 0.95);

        $crawler = $this->card($browser, PlayerFixture::PLAYER_REGULAR);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('turbo-frame#player-card .players-card.msp-card'));
        self::assertCount(1, $crawler->filter('#players-card-name'));
        self::assertSame('#PLAYER1', trim($crawler->filter('#players-card-name .players-card-code')->text()));
        // The name leads to the profile, out of the card's frame
        self::assertSame('/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, $crawler->filter('#players-card-name a')->attr('href'));
        self::assertSame('_top', $crawler->filter('#players-card-name a')->attr('data-turbo-frame'));
        self::assertCount(1, $crawler->filter('[data-players-card-close]'));
        self::assertStringContainsString('Turbo-Frame', (string) $browser->getResponse()->headers->get('Vary'));
        // #2 behind Admin today, #1 a week ago (14 Jun)
        self::assertSame(['Place of 2', 'Rating', 'Best, 10 Jun'], $crawler->filter('.players-card-numbers dt')->each(static fn (Crawler $label): string => $label->text()));
        self::assertStringStartsWith('#2', trim($crawler->filter('.players-card-numbers dd')->eq(0)->text()));
        self::assertCount(1, $crawler->filter('.players-card-numbers .lb-move.lb-move-down'));
        // 873 today, 900 a week ago
        $points = $crawler->filter('.players-card-numbers .lb-move-points.lb-move-down');
        self::assertSame("▼\u{a0}27", $points->filter('[aria-hidden="true"]')->text());
        self::assertSame('Rating −27 since 14 Jun', $points->filter('.visually-hidden')->text());
        self::assertSame('#1', trim($crawler->filter('.players-card-numbers dd')->eq(2)->text()));
        // Both charts with a switch between them, the rating first; the last stored day is yesterday
        $this->assertOneChartWithASwitch($crawler->filter('.msp-card'));
        self::assertCount(1, $crawler->filter('.msp-days--small'));
        self::assertSame(['10 Jun', '20 Jun'], $crawler->filter('.players-card-axis span')->each(static fn (Crawler $day): string => $day->text()));
        // The parts of the player card
        self::assertCount(1, $crawler->filter('.players-card-head .players-card-level'));
        self::assertGreaterThanOrEqual(3, $crawler->filter('.players-card-shortcuts a')->count());

        foreach ($crawler->filter('a[href^="/en/player"]') as $link) {
            self::assertInstanceOf(\DOMElement::class, $link);
            self::assertSame('_top', $link->getAttribute('data-turbo-frame'));
        }
    }

    /**
     * From the player's own page: the same story without the person, who is behind it, and the ways on instead of the buttons
     */
    public function testOpenedFromTheProfileItHasATitleInsteadOfThePerson(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_ADMIN);
        $this->rateWithHistory(PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/msp-rating/card/' . PlayerFixture::PLAYER_REGULAR . '?standing=1', server: ['HTTP_TURBO_FRAME' => self::FRAME]);
        self::assertResponseIsSuccessful();
        $card = $crawler->filter('turbo-frame#player-card [data-testid="standing-rating-card"]');
        self::assertSame('MSP Rating', trim($card->filter('#players-card-name')->text()));
        self::assertCount(1, $card->filter('.standing-card-head .players-card-close'));
        self::assertCount(1, $card->filter('.msp-days'));
        self::assertCount(0, $card->filter('.lb-avatar, .players-card-shortcuts, .players-card-actions'));
        self::assertCount(1, $card->filter('a.players-card-line[href="/en/msp-rating"][data-turbo-frame="_top"]'));
        self::assertCount(1, $card->filter('a.players-card-line[href$="#msp-rating"][data-turbo-frame="_top"]'));
    }

    public function testAGainIsAnArrowAndANewPlayerHasNoChartYet(): void
    {
        $browser = $this->browser();
        $this->rateWithHistory(PlayerFixture::PLAYER_REGULAR, 0.95);
        $this->rateWithHistory(PlayerFixture::PLAYER_ADMIN);

        $points = $this->card($browser, PlayerFixture::PLAYER_REGULAR)->filter('.players-card-numbers .lb-move-points');
        self::assertSame("▲\u{a0}50", $points->filter('[aria-hidden="true"]')->text());
        self::assertSame('Rating +50 since 14 Jun', $points->filter('.visually-hidden')->text());

        $new = $this->card($browser, PlayerFixture::PLAYER_ADMIN);
        self::assertSame('Best place', $new->filter('.players-card-numbers dt')->eq(2)->text());
        self::assertCount(0, $new->filter('canvas, .msp-days-switch'));
        self::assertStringContainsString('after a second day on the leaderboard', $new->filter('.msp-story-note')->text());
    }

    /**
     * Favorite and Compare stay in the frame: they come back to the rating card, not to the player card
     */
    public function testFavoriteComesBackToTheRatingCard(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_WITH_STRIPE);
        $this->rateWithHistory(PlayerFixture::PLAYER_REGULAR);

        $star = $this->card($browser, PlayerFixture::PLAYER_REGULAR)->filter('.players-card-buttons a.players-card-favorite');
        self::assertCount(0, $star->filter('.is-on'));
        $browser->request('GET', (string) $star->attr('href'), server: ['HTTP_TURBO_FRAME' => self::FRAME]);
        self::assertResponseRedirects('/en/msp-rating/card/' . PlayerFixture::PLAYER_REGULAR);

        self::assertCount(1, $this->card($browser, PlayerFixture::PLAYER_REGULAR)->filter('.players-card-buttons a.players-card-favorite.is-on'));

        // One's own card: only the way to the profile
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $own = $this->card($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertCount(1, $own->filter('.players-card-buttons.is-own > *'));
        self::assertCount(0, $own->filter('.players-card-favorite'));
    }

    public function testADirectVisitIsANoindexPageWithTheProfileAsCanonical(): void
    {
        $browser = $this->browser();
        $this->rateWithHistory(PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/msp-rating/card/' . PlayerFixture::PLAYER_REGULAR);

        self::assertResponseIsSuccessful();
        self::assertSame('noindex, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertStringEndsWith('/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, (string) $crawler->filter('link[rel="canonical"]')->attr('href'));
    }

    public function testTheProfileBlockLoadsIntoItsOwnFrame(): void
    {
        $browser = $this->browser();
        $this->rateWithHistory(PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/msp-rating/card/' . PlayerFixture::PLAYER_REGULAR, server: ['HTTP_TURBO_FRAME' => self::PROFILE_FRAME]);

        self::assertResponseIsSuccessful();
        $block = $crawler->filter('turbo-frame#msp-rating-history .msp-profile-history');
        self::assertCount(1, $block);
        self::assertCount(0, $crawler->filter('.players-card'));
        $this->assertOneChartWithASwitch($block);
        // Only the card writes the first and the last day under a chart without axes
        self::assertCount(0, $block->filter('.msp-days--small, .players-card-axis'));
    }

    public function testWithoutAPlaceOnTwoDaysTheRatingStandsAloneWithoutASwitch(): void
    {
        $browser = $this->browser();
        $this->rateWithHistory(PlayerFixture::PLAYER_REGULAR);
        $this->database()->executeStatement(
            "UPDATE player_rating_snapshot SET elo_rank = NULL, best_elo_rank = NULL WHERE player_id = :id AND snapshot_date < '2026-06-20'",
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );

        foreach ([self::FRAME, self::PROFILE_FRAME] as $frame) {
            $crawler = $this->card($browser, PlayerFixture::PLAYER_REGULAR, $frame);
            self::assertCount(1, $crawler->filter('.msp-days-chart[data-chart="rating"] canvas'), $frame);
            self::assertCount(0, $crawler->filter('.msp-days-chart[data-chart="place"], .msp-days-switch input'), $frame);
            self::assertSame('Rating day by day', $crawler->filter('.msp-days-switch')->text(), $frame);
        }

        // Rated for one day only: the sentence, on the profile too
        $this->rateWithHistory(PlayerFixture::PLAYER_ADMIN);
        $new = $this->card($browser, PlayerFixture::PLAYER_ADMIN, self::PROFILE_FRAME);
        self::assertCount(0, $new->filter('canvas, .msp-days-switch'));
        self::assertStringContainsString('after a second day on the leaderboard', $new->filter('.msp-story-note')->text());
    }

    public function testAPlayerOffTheLadderHasNoCard(): void
    {
        $browser = $this->browser();

        // Not rated
        $crawler = $this->card($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, $crawler->filter('turbo-frame#player-card .players-card-unavailable'));

        // Opted out of rankings
        $this->rateWithHistory(PlayerFixture::PLAYER_REGULAR);
        $this->database()->executeStatement('UPDATE player SET ranking_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $this->card($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertResponseStatusCodeSame(404);

        $browser->request('GET', '/en/msp-rating/card/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseStatusCodeSame(404);

        // The profile's frame answers an empty frame
        $crawler = $browser->request('GET', '/en/msp-rating/card/' . PlayerFixture::PLAYER_REGULAR, server: ['HTTP_TURBO_FRAME' => self::PROFILE_FRAME]);
        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, $crawler->filter('turbo-frame#msp-rating-history'));
    }

    public function testAPrivatePlayerHasNoCardEvenForTheAllowedFriend(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->rateWithHistory(PlayerFixture::PLAYER_PRIVATE);

        $this->card($browser, PlayerFixture::PLAYER_PRIVATE);
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString('Jane Smith', (string) $browser->getResponse()->getContent());
    }

    public function testAPlayerTheViewerBlockedHasNoCard(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_ADMIN);
        $this->rateWithHistory(PlayerFixture::PLAYER_WITH_STRIPE);
        $this->database()->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_WITH_FAVORITES, 'blocked' => PlayerFixture::PLAYER_WITH_STRIPE],
        );

        $this->card($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertResponseIsSuccessful();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->card($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME, (string) $browser->getResponse()->getContent());
    }

    public function testTheCardCostsFourStatementsForAGuest(): void
    {
        $browser = $this->browser();
        $this->rateWithHistory(PlayerFixture::PLAYER_REGULAR);

        $this->startCountingQueries($browser);
        $this->card($browser, PlayerFixture::PLAYER_REGULAR);

        self::assertResponseIsSuccessful();
        // The profile (place + the compared day's place), the rating + ladder size, the stored days, "What counts"
        $this->assertQueryCountAtMost($browser, 4, 'MSP Rating card for a guest');
    }

    private function browser(null|string $viewerId = null): KernelBrowser
    {
        $browser = self::createClient();
        self::getContainer()->set(ClockInterface::class, new MockClock(new DateTimeImmutable('2026-06-21 12:00', new DateTimeZone('UTC'))));

        if ($viewerId !== null) {
            TestingLogin::asPlayer($browser, $viewerId);
        }

        return $browser;
    }

    /** The card and the profile share it: the rating first, the place on the same spot behind radio buttons with a name */
    private function assertOneChartWithASwitch(Crawler $page): void
    {
        self::assertCount(1, $page->filter('.msp-days .msp-days-charts'));
        self::assertSame(['rating', 'place'], $page->filter('.msp-days-chart')->each(static fn (Crawler $chart): null|string => $chart->attr('data-chart')));
        self::assertCount(2, $page->filter('.msp-days-chart canvas[role="img"][aria-label]'));
        self::assertSame('Day by day', $page->filter('.msp-days-switch [role="radiogroup"]')->attr('aria-label'));
        self::assertSame(['rating', 'place'], $page->filter('.msp-days-switch input[type="radio"]')->each(static fn (Crawler $choice): null|string => $choice->attr('value')));
        self::assertSame('rating', $page->filter('.msp-days-switch input[checked]')->attr('value'));
    }

    private function card(KernelBrowser $browser, string $playerId, string $frame = self::FRAME): Crawler
    {
        return $browser->request('GET', '/en/msp-rating/card/' . $playerId, server: ['HTTP_TURBO_FRAME' => $frame]);
    }

    private function database(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }

    /**
     * Rated today ($rating), and on the stored days 10-20 Jun at 0.9 - the only one rated then is place 1
     */
    private function rateWithHistory(string $playerId, float $rating = 0.8734): void
    {
        $database = $this->database();
        $database->executeStatement(
            'INSERT INTO player_elo (id, player_id, pieces_count, elo_rating, computed_at) VALUES (:id, :player, 500, :rating, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'rating' => $rating],
        );

        if ($playerId === PlayerFixture::PLAYER_ADMIN) {
            return;
        }

        for ($day = 10; $day <= 20; $day++) {
            $database->executeStatement(
                'INSERT INTO player_rating_snapshot (id, player_id, pieces_count, snapshot_date, elo_rating, elo_rank, computed_at) VALUES (gen_random_uuid(), :player, 500, :day, 0.9, 1, ' . TestClock::SQL_NOW . ')',
                ['player' => $playerId, 'day' => sprintf('2026-06-%02d', $day)],
            );
        }
    }
}
