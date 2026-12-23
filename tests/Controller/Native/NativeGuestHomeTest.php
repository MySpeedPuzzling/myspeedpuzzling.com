<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\CommunityShowcase;
use SpeedPuzzling\Web\Tests\CommunityShowcaseScenario;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The apps' guest Home (docs/features/mobile-apps/guest-home.md): the wall of covers, the catalogue's numbers and
 * today's community (CommunityShowcase) - one snapshot for every guest, with the widget's rules for who is named.
 */
final class NativeGuestHomeTest extends WebTestCase
{
    private const string URL = '/native/en/welcome';
    private const string HELD_BACK_IMAGE = 'puzzles/held-back-cover.jpg';
    private const string SECRET_IMAGE = 'puzzles/secret-cover.jpg';

    public function testTheWallShowsLandscapeCoversOfSolvedPuzzlesAndNeverAHeldBackOne(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        // Every solved puzzle gets a landscape cover, but one is still held back and one is a portrait
        CommunityShowcaseScenario::coversOnSolvedPuzzles($connection);
        $connection->executeStatement(
            "UPDATE puzzle SET image = :image, hide_image_until = " . TestClock::SQL_NOW . " + INTERVAL '3 days' WHERE id = :id",
            ['image' => self::HELD_BACK_IMAGE, 'id' => PuzzleFixture::PUZZLE_500_01],
        );
        $connection->executeStatement(
            "UPDATE puzzle SET image = 'puzzles/portrait-cover.jpg', image_ratio = 0.75 WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_1000_01],
        );
        // Licensed-character art stays off the wall (App Review 5.2), whatever the case or the accent
        $connection->executeStatement(
            "UPDATE puzzle SET name = 'Disney Pixar Color Palette', image = 'puzzles/licensed-disney.jpg' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_500_02],
        );
        $connection->executeStatement(
            "UPDATE puzzle SET name = 'POKÉMON Collage', image = 'puzzles/licensed-pokemon.jpg' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_1000_02],
        );
        // The licence only in the image's file name
        $connection->executeStatement(
            "UPDATE puzzle SET name = 'Puzzling Emotions', image = 'puzzles/ravensburger-disney-pixar-emotions.jpg' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_1000_03],
        );
        $solvedPuzzles = $connection->fetchOne('SELECT COUNT(*) FROM puzzle_statistics WHERE solved_times_count > 0');
        self::assertIsNumeric($solvedPuzzles);
        self::assertGreaterThanOrEqual(CommunityShowcase::WALL_MINIMUM + 2, (int) $solvedPuzzles, 'No canary: too few solved puzzles in the fixtures for a wall.');

        $crawler = $browser->request('GET', self::URL, server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['iOS']]);

        self::assertResponseIsSuccessful();
        $wall = $crawler->filter('[data-testid="cover-wall"]');
        self::assertCount(1, $wall);
        self::assertSame('true', $wall->attr('aria-hidden'));
        self::assertCount(4, $wall->filter('.cover-wall-row'));
        // Each row's six covers four times over (a seamless loop that never shows a row's end)
        self::assertCount(96, $wall->filter('img'));
        $html = $wall->html();
        self::assertStringContainsString('/preset:puzzle_small/plain/puzzles/cover-', $html);
        self::assertStringNotContainsString(self::HELD_BACK_IMAGE, $html, 'A held-back cover is on the wall.');
        self::assertStringNotContainsString('portrait-cover', $html, 'A portrait cover is cropped into a landscape tile.');
        self::assertStringNotContainsString('licensed-disney', $html, 'Disney art is on the wall.');
        self::assertStringNotContainsString('licensed-pokemon', $html, 'Pokémon art is on the wall.');
        self::assertStringNotContainsString('disney-pixar-emotions', $html, 'Pixar art named by its file only is on the wall.');
        // The drift goes on from the clock, it never starts over on a Home tap
        self::assertMatchesRegularExpression('/animation-delay: -\d+s/', (string) $wall->filter('.cover-wall-row')->first()->attr('style'));
    }

    public function testFewCoversLeaveTheWallOutAndRepeatWhenEnough(): void
    {
        self::assertSame([], CommunityShowcase::rows(['a', 'b', 'c']));

        $rows = CommunityShowcase::rows(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h', 'i', 'j']);
        self::assertCount(4, $rows);
        foreach ($rows as $row) {
            self::assertCount(6, $row);
        }
        self::assertSame(['a', 'b', 'c', 'd', 'e', 'f'], $rows[0]);
        self::assertSame(['g', 'h', 'i', 'j', 'a', 'b'], $rows[1]);
    }

    public function testAFullCatalogueGivesTheHomepagesFiveRowsDifferentCoversAndTheAppsFourStayTheSame(): void
    {
        $covers = array_map(static fn (int $number): string => 'cover-' . $number, range(1, CommunityShowcase::WALL_COVERS));

        $web = CommunityShowcase::rows($covers, CommunityShowcase::WALL_ROWS_WEB);
        self::assertCount(5, $web);
        self::assertCount(30, array_unique(array_merge(...$web)), 'A cover repeats on the homepage wall although there are enough.');

        // The apps' four rows are the first 24 covers, as before the homepage got its fifth row
        $app = CommunityShowcase::rows($covers);
        self::assertCount(4, $app);
        self::assertSame(array_slice($web, 0, 4), $app);
        self::assertSame(array_slice($covers, 0, 24), array_merge(...$app));

        // Fewer covers repeat by modulo, as always
        $fewer = CommunityShowcase::rows(array_slice($covers, 0, 24), CommunityShowcase::WALL_ROWS_WEB);
        self::assertSame($fewer[0], $fewer[4]);
    }

    public function testTheWallLeavesOutASecretPuzzle(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        CommunityShowcaseScenario::coversOnSolvedPuzzles($connection);
        // The most solved puzzle becomes a competition's secret puzzle before its reveal
        $connection->executeStatement(
            "UPDATE puzzle SET image = :image, hide_until = " . TestClock::SQL_NOW . " + INTERVAL '3 days' WHERE id = :id",
            ['image' => self::SECRET_IMAGE, 'id' => PuzzleFixture::PUZZLE_500_01],
        );

        $crawler = $browser->request('GET', self::URL, server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['iOS']]);

        self::assertResponseIsSuccessful();
        $wall = $crawler->filter('[data-testid="cover-wall"]');
        self::assertCount(1, $wall, 'No canary: the wall is left out.');
        self::assertStringContainsString('/preset:puzzle_small/plain/puzzles/cover-', $wall->html());
        self::assertStringNotContainsString(self::SECRET_IMAGE, $wall->html(), 'A secret puzzle is on the wall before its reveal.');
    }

    public function testTodaysCommunityHidesASecretPuzzleAndAHeldBackImageAndShowsAnUnapprovedPuzzlesCover(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        CommunityShowcaseScenario::todaysSolves($connection);

        $crawler = $browser->request('GET', self::URL, server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['Android']]);

        self::assertResponseIsSuccessful();
        CommunityShowcaseScenario::assertTodayShowsOnlyPublicCovers($crawler->filter('[data-testid="community-today"]'));

        // The home-screen widget reads the same rows: the unapproved puzzle's solve is there too, and its JSON (a
        // pinned native contract) carries no image at all - nothing to change in it
        $browser->request('GET', '/native/widget/community_v1.json');
        self::assertResponseIsSuccessful();
        /** @var array{latest: list<array<string, mixed>>} $widget */
        $widget = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(3, $widget['latest']);
        self::assertSame(['seconds', 'pieces', 'puzzle', 'brand', 'player', 'country', 'at'], array_keys($widget['latest'][0]));
        self::assertSame('Puzzle 20', $widget['latest'][0]['puzzle']);
        self::assertStringNotContainsString(CommunityShowcaseScenario::TODAY_SECRET_NAME, (string) $browser->getResponse()->getContent());
    }

    public function testTodaysCommunityNamesTheLatestSolvesWithTheirTimeOrNoneForARelaxSolve(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        foreach ([[2200, '3 minutes'], [null, '2 minutes']] as [$seconds, $ago]) {
            $connection->executeStatement(
                "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, puzzling_type, puzzlers_count)
                 VALUES (:id, :player, :puzzle, :seconds, " . TestClock::SQL_NOW . " - INTERVAL '{$ago}', " . TestClock::SQL_NOW . " - INTERVAL '{$ago}', true, false, 'solo', 1)",
                ['id' => Uuid::uuid7()->toString(), 'player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => PuzzleFixture::PUZZLE_500_02, 'seconds' => $seconds],
            );
        }

        $crawler = $browser->request('GET', self::URL, server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['Android']]);

        self::assertResponseIsSuccessful();
        $today = $crawler->filter('[data-testid="community-today"]');
        self::assertCount(1, $today);
        $solves = $today->filter('a.community-today-solve');
        self::assertCount(3, $solves);
        // The newest first: the relax solve has no time, only when
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $solves->eq(0)->text());
        self::assertCount(0, $solves->eq(0)->filter('.community-today-seconds'));
        self::assertCount(1, $solves->eq(0)->filter('.community-today-ago'));
        // Under an hour without the empty hours
        self::assertSame('36:40', $solves->eq(1)->filter('.community-today-seconds')->text());
        self::assertSame('/en/puzzle/' . PuzzleFixture::PUZZLE_500_02, $solves->eq(0)->attr('href'));
        self::assertSame('/en/recent-activity', $today->filter('[data-testid="community-today-more"]')->attr('href'));
        self::assertMatchesRegularExpression('/\d+ puzzles finished by \d+ puzzlers?/', $today->filter('.community-today-sum')->text());
    }

    public function testTheNumbersAreRoundedDownFloors(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', self::URL, server: ['HTTP_USER_AGENT' => NativeAppPurchaseCanaryTest::APP_USER_AGENTS['iOS']]);

        self::assertResponseIsSuccessful();
        self::assertMatchesRegularExpression('/^[\d,]+\+ puzzles\s+[\d,]+\+ puzzlers$/', trim($crawler->filter('[data-testid="native-welcome-numbers"]')->text()));
    }
}
