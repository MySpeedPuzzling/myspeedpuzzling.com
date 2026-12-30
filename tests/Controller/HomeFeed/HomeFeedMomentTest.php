<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\HomeFeed;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * The big moment card (templates/home_feed/cards/_moment.html.twig) and the quiet row beside it (_row.html.twig): what its headline says is not said again, what it
 * does not say (a milestone, a personal best under a record) is never lost, the light behind the picture costs no
 * request of its own, and it stays a finish like every other one - its link, its footer, its place in the list.
 */
final class HomeFeedMomentTest extends WebTestCase
{
    use HomeFeedSeeding;

    private const string VIEWER = PlayerFixture::PLAYER_REGULAR;

    public function testARecordAndAPersonalBestStandLargeAndSayEverythingOnce(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        /** @var list<string> $puzzles */
        $puzzles = $database->fetchFirstColumn('SELECT id FROM puzzle p WHERE hide_until IS NULL AND NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) ORDER BY id LIMIT 4');
        self::assertCount(4, $puzzles);
        $database->executeStatement("UPDATE puzzle SET image = 'big-moment.jpg', image_ratio = 1.5 WHERE id IN (:a, :b, :d)", ['a' => $puzzles[0], 'b' => $puzzles[1], 'd' => $puzzles[3]]);
        $database->executeStatement('UPDATE puzzle SET image = NULL WHERE id = :c', ['c' => $puzzles[2]]);

        // The viewer solved the first one in 41:12; hours apart, so no two results group
        self::insertFeedTime($container, self::VIEWER, $puzzles[0], 2472, 60 * 24 * 3);
        $record = self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $puzzles[0], 2300, 30);
        $best = self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_STRIPE, $puzzles[1], 3600, 130);
        $noPicture = self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $puzzles[2], 2400, 250);
        $third = self::insertFeedTime($container, PlayerFixture::PLAYER_WITH_STRIPE, $puzzles[3], 3000, 380);
        self::backfillHomeFeed($container);
        $recordFacts = ['puzzle_record' => true, 'rank' => 1, 'of' => 2000, 'record_previous' => 2400, 'pb_previous' => 2360, 'nth_result' => 500];
        $cards = [
            'record' => self::facts($database, $record, $recordFacts),
            'best' => self::facts($database, $best, ['rank' => 300, 'of' => 420, 'pb_previous' => 3645, 'nth_of_brand' => 50]),
            'noPicture' => self::facts($database, $noPicture, $recordFacts),
            'third' => self::facts($database, $third, $recordFacts),
        ];

        TestingLogin::asPlayer($browser, self::VIEWER);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();

        $card = $crawler->filter('#hf-list > article.hf-card-finish.is-moment#' . $cards['record']);
        self::assertCount(1, $card);
        self::assertSame('Fastest time on this puzzle', trim($card->filter('.hf-moment-title')->text()));
        self::assertSame('You 00:41:12', $card->filter('.hf-own-time')->text());
        self::assertSame(
            ['#1 of 2000', '1:40 faster than the old record', 'Personal best on 500 pieces by 1:00', 'Puzzle #500'],
            str_replace(self::pieces($database, $puzzles[0]) . ' pieces', '500 pieces', $card->filter('.hf-facts .result-fact')->each(static fn (Crawler $fact): string => trim($fact->text()))),
        );
        self::assertSame(self::brand($database, $puzzles[0]), trim($card->filter('.hf-moment-facts .hf-meta-brand')->text()));
        self::assertCount(1, $card->filter('a.hf-card-link'));
        self::assertCount(1, $card->filter('.post-footer'));

        // The light is the picture once more: every attribute the browser picks the file by is the same
        $picture = $card->filter('img.hf-moment-picture');
        $light = $card->filter('img.hf-moment-light');

        foreach (['src', 'srcset', 'sizes', 'loading', 'fetchpriority'] as $attribute) {
            self::assertSame($picture->attr($attribute), $light->attr($attribute), $attribute);
        }

        $card = $crawler->filter('article.is-moment#' . $cards['best']);
        self::assertSame('Personal best', trim($card->filter('.hf-moment-title')->text()));
        self::assertCount(0, $card->filter('.hf-own-time'));
        self::assertStringNotContainsString('Personal best', $card->filter('.hf-facts')->text());
        self::assertStringContainsString('45 s faster than before on', $card->filter('.hf-facts')->text());
        self::assertStringContainsString(self::brand($database, $puzzles[1]) . ' #50', $card->filter('.hf-facts')->text());
        self::assertCount(0, $card->filter('.hf-meta-brand'), 'A fact has named the brand');

        // Without a picture the same words stand on a low card, with no place kept for a picture
        $low = $crawler->filter('#hf-list > article.is-moment#' . $cards['noPicture']);
        self::assertSame('Fastest time on this puzzle', trim($low->filter('.hf-moment-title')->text()));
        self::assertStringContainsString('Puzzle #500', $low->filter('.hf-facts')->text());
        self::assertCount(0, $low->filter('.hf-moment-stage, .hf-line-no-picture'));

        // The picture's place is kept in its own shape before it has loaded
        self::assertSame('--hf-moment-ratio: 1.5', $crawler->filter('#' . $cards['record'] . ' .hf-moment-stage')->attr('style'));

        // Only the first cards of Home itself load at once, a page read while scrolling never
        self::assertSame('eager', $crawler->filter('#' . $cards['record'] . ' img.hf-moment-picture')->attr('loading'));
        self::assertSame([$cards['record']], $crawler->filter('article:has(img[fetchpriority="high"])')->each(static fn (Crawler $first): string => (string) $first->attr('id')));
        self::assertSame('lazy', $crawler->filter('#' . $cards['third'] . ' img.hf-moment-picture')->attr('loading'));
        $crawler = $browser->request('GET', '/en/hub/feed?chip=records');
        self::assertResponseIsSuccessful();
        self::assertSame('lazy', $crawler->filter('#' . $cards['record'] . ' img.hf-moment-picture')->attr('loading'));
    }

    public function testAnOrdinaryFinishIsAQuietRowUnderToday(): void
    {
        $browser = self::createClient();
        $container = self::getContainer();
        $database = $container->get(Connection::class);
        /** @var list<string> $puzzles */
        $puzzles = $database->fetchFirstColumn('SELECT id FROM puzzle p WHERE hide_until IS NULL AND NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id) ORDER BY id LIMIT 3');
        self::assertCount(3, $puzzles);
        $places = [];

        // [place, of]: only the first three of at least ten are worth a word on somebody else's row
        foreach ([[900, 1500], [2, 95], [2, 4]] as $i => [$rank, $of]) {
            $time = self::insertFeedTime($container, PlayerFixture::PLAYER_ADMIN, $puzzles[$i], 3000, 30 + 120 * $i);
            self::backfillHomeFeed($container);
            $places[] = self::facts($database, $time, ['rank' => $rank, 'of' => $of]);
        }

        // Today's numbers are cached outside the database: a test before this one on the same worker may have left 0 there
        $container->get(CacheInterface::class)->delete('home_feed_rail_today_v1');
        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();

        foreach ($places as $place) {
            $row = $crawler->filter('#hf-list > article.hf-card-row#' . $place);
            self::assertCount(1, $row);
            self::assertSame('00:50:00', $row->filter('.hf-line-end .hf-time')->text());
            self::assertCount(1, $row->filter('.hf-line-end .hf-menu-button'), 'The card\'s ⋯ stays');
            self::assertCount(1, $row->filter('.post-footer'));
            self::assertCount(0, $row->filter('.hf-meta-brand'));
        }

        self::assertCount(0, $crawler->filter('#' . $places[0] . ' .hf-facts'));
        self::assertStringContainsString('#2 of 95', $crawler->filter('#' . $places[1] . ' .hf-facts')->text());
        self::assertCount(0, $crawler->filter('#' . $places[2] . ' .hf-facts'));

        // "Today" stands above the list, never in it, and knows the chip from #home-feed
        self::assertCount(1, $crawler->filter('#home-feed[data-hf-chip="all"] > .hf-heading + #hf-list'));
        self::assertCount(0, $crawler->filter('#hf-list .hf-heading'));
        self::assertMatchesRegularExpression('/^\\d+ puzzles? by \\d+ puzzlers?$/', trim($crawler->filter('.hf-heading-numbers')->text()));
        $crawler = $browser->request('GET', '/en/hub?chip=records');
        self::assertCount(1, $crawler->filter('#home-feed[data-hf-chip="records"]'));
        self::assertCount(0, $crawler->filter('.hf-people .label-pill--you'), 'a guest is nobody here');

        // The same rows for the one who did them: "You" stands in the name's own box, so it never wraps away from it
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $people = $browser->request('GET', '/en/hub')->filter('#hf-list > article.is-own#' . $places[1] . ' .hf-people .hf-person');
        self::assertCount(1, $people);
        self::assertSame('You', trim($people->filter('a.hf-name + .label-pill--you')->text()));

        // On their own finishes the place always stands, a win only among the first three
        foreach (['#900 of 1500', '#2 of 95', '#2 of 4'] as $i => $place) {
            $fact = $browser->getCrawler()->filter('#' . $places[$i] . ' .hf-facts .result-fact');
            self::assertSame($place . ' on this puzzle', trim($fact->text()));
            self::assertCount($i === 0 ? 0 : 1, $fact->filter('.result-fact-win'));
        }
    }

    /**
     * @param array<string, bool|int> $facts
     * @return string the card's id
     */
    private static function facts(Connection $database, string $timeId, array $facts): string
    {
        $event = $database->fetchOne(
            'UPDATE feed_event SET facts = CAST(:facts AS jsonb) WHERE solving_time_id = :id RETURNING id',
            ['facts' => json_encode($facts), 'id' => $timeId],
        );
        self::assertIsString($event);

        return 'feed-card-' . $event;
    }

    private static function brand(Connection $database, string $puzzleId): string
    {
        $brand = $database->fetchOne('SELECT m.name FROM puzzle p JOIN manufacturer m ON m.id = p.manufacturer_id WHERE p.id = :id', ['id' => $puzzleId]);
        self::assertIsString($brand);

        return $brand;
    }

    private static function pieces(Connection $database, string $puzzleId): string
    {
        $pieces = $database->fetchOne('SELECT pieces_count FROM puzzle WHERE id = :id', ['id' => $puzzleId]);
        self::assertIsInt($pieces);

        return number_format($pieces);
    }
}
