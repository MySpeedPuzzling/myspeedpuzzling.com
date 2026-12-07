<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultPhotos;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetSharedResultPhotos;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\SharedResultPhotosPage;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * docs/features/result-photos.md, phase 3 - the puzzle page's "Photos from players" row, the profile's "Photos" row,
 * their "See all" grids and the leaderboard's camera.
 *
 * Seeded on PUZZLE_500_02 (newest first):
 * - TIME_45_UNBOXED (Sarah, 10-12): shown, but needs verification - never in a row
 * - TIME_37 (Jane, private, 10-12): shown - only to whoever sees her
 * - TIME_33 (Michael, 10-05): shown, a cover
 * - TIME_08 (John, 10-04): shown, a cover and two more photos
 * - ADMIN_BEST (Admin, 09-06, his best): not shown to others - his own result's camera only
 */
final class ResultPhotosStripTest extends WebTestCase
{
    private const string PUZZLE = PuzzleFixture::PUZZLE_500_02;
    private const string JOHN = PlayerFixture::PLAYER_REGULAR;
    private const string ADMIN = PlayerFixture::PLAYER_ADMIN;
    private const string MICHAEL = PlayerFixture::PLAYER_WITH_FAVORITES;
    /** The admin's best time on the puzzle (2100 s, 09-06) - its leaderboard row */
    private const string ADMIN_BEST = '018d0007-0000-0000-0000-000000000004';
    private const string IOS = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.3.1; build/1300; Hotwire Native iOS; bridge-components: [button top-bar nav-badges]';

    public function testThePuzzlePageDrawsTheRowsSlotAndItsFrameListsNewestResultFirstCoverFirst(): void
    {
        $browser = $this->browser();
        $this->seed();

        $crawler = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertResponseIsSuccessful();
        $strip = $crawler->filter('[data-testid="result-photos"]');
        self::assertCount(1, $strip);
        self::assertSame('4', trim($strip->filter('.rp-strip-count')->text()));
        self::assertSame('/en/puzzle/' . self::PUZZLE . '/photos', $strip->filter('.rp-strip-all')->attr('href'));
        $frame = $strip->filter('turbo-frame#' . SharedResultPhotosPage::STRIP_FRAME_ID);
        self::assertSame('lazy', $frame->attr('loading'));
        self::assertMatchesRegularExpression('~^/en/puzzle/' . self::PUZZLE . '/photos\?v=[0-9a-f]{12}$~', (string) $frame->attr('src'));
        // The slot at the row's final size: placeholders, no photo yet
        self::assertCount(4, $frame->filter('.rp-tile-placeholder'));
        self::assertCount(0, $frame->filter('img'));

        $row = $this->frame($browser, (string) $frame->attr('src'));
        self::assertSame(['michael-cover', 'john-cover', 'john-second', 'john-third'], $this->tiles($row));
        // One viewer per result, on all of that result's photos; each tile with its player's avatar
        self::assertCount(2, $row->filter('[data-controller="photo-viewer"]'));
        self::assertCount(3, $row->filter('[data-controller="photo-viewer"]')->eq(1)->filter('[data-photo-viewer-target="item"]'));
        self::assertSame('/en/result/' . PuzzleSolvingTimeFixture::TIME_08, $row->filter('[data-controller="photo-viewer"]')->eq(1)->attr('data-photo-viewer-result-url-value'));
        self::assertCount(4, $row->filter('.rp-tile-player'));
        self::assertCount(0, $row->filter('.rp-tile-more'), 'Five or fewer: no "+N"');
        self::assertSame('Vary', $this->varyHeader($browser));

        // The leaderboard's camera: the result detail's count (cover + photos), plain pill
        $cameras = $this->cameras($crawler);
        self::assertSame(['3', '1'], [$cameras[PuzzleSolvingTimeFixture::TIME_08] ?? null, $cameras[PuzzleSolvingTimeFixture::TIME_33] ?? null]);
        self::assertArrayNotHasKey(self::ADMIN_BEST, $cameras, 'Not shown to others');
    }

    public function testAResultsOwnPrivatePhotosGetTheCameraForThemButNoPlaceInTheRow(): void
    {
        $browser = $this->browser();
        $this->seed();
        TestingLogin::asPlayer($browser, self::ADMIN);

        $crawler = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertSame('1', $this->cameras($crawler)[self::ADMIN_BEST] ?? null);
        self::assertSame('4', trim($crawler->filter('.rp-strip-count')->text()));
        self::assertNotContains('admin-cover', $this->tiles($this->frame($browser, (string) $crawler->filter('turbo-frame#result-photos-strip')->attr('src'))));
    }

    /**
     * Jane is private, Michael on her allow list: the row shows her photos to him only. The rows are what others are
     * shown - a private player's photos are shown to her friends, so she finds hers on her results, not in the rows.
     */
    public function testThePrivatePlayersPhotosAreListedOnlyForWhoeverSeesHer(): void
    {
        $browser = $this->browser();
        $this->seed();
        TestingLogin::asPlayer($browser, self::MICHAEL);

        $row = $this->frame($browser, '/en/puzzle/' . self::PUZZLE . '/photos');
        self::assertSame(['jane-cover', 'michael-cover', 'john-cover', 'john-second', 'john-third'], $this->tiles($row));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        self::assertNotContains('jane-cover', $this->tiles($this->frame($browser, '/en/puzzle/' . self::PUZZLE . '/photos')));

        TestingLogin::asPlayer($browser, self::ADMIN);
        $row = $this->frame($browser, '/en/puzzle/' . self::PUZZLE . '/photos');
        self::assertNotContains('jane-cover', $this->tiles($row));
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, (string) $browser->getResponse()->getContent());
    }

    public function testTheStampChangesWithWhatTheRowShows(): void
    {
        $browser = $this->browser();
        $this->seed();
        $query = self::getContainer()->get(GetSharedResultPhotos::class);
        $before = $query->summaryOfPuzzle(self::PUZZLE);

        self::assertEquals($before, $query->summaryOfPuzzle(self::PUZZLE), 'The same photos, the same stamp');

        // Reordered: another stamp
        $this->connection()->executeStatement("UPDATE result_photo SET position = 4 WHERE path LIKE '%john-second.jpg'");
        $reordered = $query->summaryOfPuzzle(self::PUZZLE);
        self::assertSame(4, $reordered->count);
        self::assertNotSame($before->version, $reordered->version);

        // Switched off: one fewer, another stamp
        $this->connection()->executeStatement('UPDATE result_media SET photos_public = false WHERE puzzle_solving_time_id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_33]);
        $off = $query->summaryOfPuzzle(self::PUZZLE);
        self::assertSame(3, $off->count);
        self::assertNotSame($reordered->version, $off->version);

        // None left: nothing on the page, no statement for the frame
        $this->connection()->executeStatement('UPDATE result_media SET photos_public = false');
        self::assertFalse($query->summaryOfPuzzle(self::PUZZLE)->hasAny());
        $crawler = $browser->request('GET', '/en/puzzle/' . self::PUZZLE);
        self::assertCount(0, $crawler->filter('[data-testid="result-photos"]'));
    }

    public function testLeftOutAreImportedResultsAndHiddenPuzzles(): void
    {
        $browser = $this->browser();
        $this->seed();

        $this->connection()->executeStatement("UPDATE puzzle_solving_time SET created_via = 'event_import' WHERE id = :id", ['id' => PuzzleSolvingTimeFixture::TIME_33]);
        self::assertNotContains('michael-cover', $this->tiles($this->frame($browser, '/en/puzzle/' . self::PUZZLE . '/photos')));

        foreach (['hide_until', 'hide_image_until'] as $column) {
            $this->connection()->executeStatement("UPDATE puzzle SET {$column} = " . TestClock::SQL_NOW . " + INTERVAL '1 day' WHERE id = :id", ['id' => self::PUZZLE]);
            self::assertSame(0, self::getContainer()->get(GetSharedResultPhotos::class)->summaryOfPlayer(self::JOHN)->count, $column);
            $this->connection()->executeStatement("UPDATE puzzle SET {$column} = NULL WHERE id = :id", ['id' => self::PUZZLE]);
        }
    }

    public function testMoreThanFiveShowPlusNOnTheFifthAndTheGridPages(): void
    {
        $browser = $this->browser();
        $this->seed();
        // 4 more results of 5 photos each: 24 photos
        foreach ([PuzzleSolvingTimeFixture::TIME_06, PuzzleSolvingTimeFixture::TIME_07] as $timeId) {
            $this->photos($timeId, 'more-' . substr($timeId, -2), 5, true);
        }
        $this->photos('018d0007-0000-0000-0000-000000000010', 'sarah-old', 5, true);
        $this->photos(PuzzleSolvingTimeFixture::TIME_31, 'admin-old', 5, true);
        self::assertSame(24, self::getContainer()->get(GetSharedResultPhotos::class)->summaryOfPuzzle(self::PUZZLE)->count);

        $row = $this->frame($browser, '/en/puzzle/' . self::PUZZLE . '/photos');
        self::assertCount(SharedResultPhotosPage::STRIP_LIMIT, $row->filter('.rp-tile:not(.rp-tile-all)'));
        $more = $row->filter('.rp-tile-more');
        self::assertCount(1, $more);
        self::assertSame('+20', trim($more->text()));
        self::assertSame('_top', $more->attr('data-turbo-frame'));
        self::assertCount(1, $row->filter('.rp-tile')->eq(4)->filter('.rp-tile-more'), 'On the fifth: a wide screen shows five');
        self::assertCount(1, $row->filter('.rp-tile-all'), 'A phone scrolls to "See all" at the end');
        // A result cut by the row's limit still opens on all of its photos
        $last = $row->filter('[data-controller="photo-viewer"]')->last();
        self::assertCount(5, $last->filter('[data-photo-viewer-target="item"]'));

        // The grid: noindex, 30 a page, "Photos" in the apps' bar
        $crawler = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/photos');
        self::assertResponseIsSuccessful();
        self::assertSame('noindex, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertCount(24, $crawler->filter('.rp-grid .rp-tile'));
        self::assertCount(0, $crawler->filter('.pagination'));

        $this->photos(PuzzleSolvingTimeFixture::TIME_37, 'jane-more', 5, true);
        $this->photos('018d0007-0000-0000-0000-000000000001', 'jane-old', 5, true);
        TestingLogin::asPlayer($browser, self::MICHAEL);
        $crawler = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/photos?page=2');
        self::assertResponseIsSuccessful();
        self::assertCount(34 - SharedResultPhotosPage::PAGE_SIZE, $crawler->filter('.rp-grid .rp-tile'));
        self::assertSame('2', trim($crawler->filter('.pagination .active')->text()));
        // A page beyond the last: the last
        $crawler = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/photos?page=99');
        self::assertSame('2', trim($crawler->filter('.pagination .active')->text()));

        $crawler = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/photos', server: ['HTTP_USER_AGENT' => self::IOS]);
        self::assertSame('Photos', $crawler->filter('title')->text());
    }

    public function testTheProfileRowListsTheirResultsAndTheirPairsResults(): void
    {
        $browser = $this->browser();
        $this->seed();
        // TIME_12: John's pair with Jane (private) - masked for a stranger, so not listed; TIME_41 the same pair
        $this->photos(PuzzleSolvingTimeFixture::TIME_12, 'pair', 1, true);

        $crawler = $browser->request('GET', '/en/player-profile/' . self::MICHAEL);
        self::assertResponseIsSuccessful();
        $strip = $crawler->filter('[data-testid="result-photos"]');
        self::assertSame('1', trim($strip->filter('.rp-strip-count')->text()));
        self::assertSame('/en/player-profile/' . self::MICHAEL . '/photos', $strip->filter('.rp-strip-all')->attr('href'));
        $row = $this->frame($browser, (string) $strip->filter('turbo-frame')->attr('src'));
        self::assertSame(['michael-cover'], $this->tiles($row));
        self::assertCount(0, $row->filter('.rp-tile-player'), 'Their own page: no avatars');

        // Her friend sees the pair's photo on John's row; a stranger does not
        TestingLogin::asPlayer($browser, self::MICHAEL);
        self::assertSame(['john-cover', 'john-second', 'john-third', 'pair-cover'], $this->tiles($this->frame($browser, '/en/player-profile/' . self::JOHN . '/photos')));
        TestingLogin::asPlayer($browser, self::ADMIN);
        self::assertSame(['john-cover', 'john-second', 'john-third'], $this->tiles($this->frame($browser, '/en/player-profile/' . self::JOHN . '/photos')));

        // The pair's photos are on Jane's own row too - for her friend; her page is not there for others
        TestingLogin::asPlayer($browser, self::MICHAEL);
        self::assertSame(['jane-cover', 'pair-cover'], $this->tiles($this->frame($browser, '/en/player-profile/' . PlayerFixture::PLAYER_PRIVATE . '/photos')));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_PRIVATE . '/photos');
        self::assertResponseIsSuccessful('Her own page is there for her');
        TestingLogin::asPlayer($browser, self::ADMIN);
        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_PRIVATE . '/photos');
        self::assertResponseStatusCodeSame(404);
        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_PRIVATE . '/photos', server: ['HTTP_TURBO_FRAME' => SharedResultPhotosPage::STRIP_FRAME_ID]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('<turbo-frame id="result-photos-strip"></turbo-frame>', (string) $browser->getResponse()->getContent());

        // The grid of a player: the puzzle under each photo
        $crawler = $browser->request('GET', '/en/player-profile/' . self::JOHN . '/photos');
        self::assertResponseIsSuccessful();
        self::assertSame('noindex, follow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertCount(3, $crawler->filter('.rp-grid-caption a[href="/en/puzzle/' . self::PUZZLE . '"]'));
    }

    public function testUnknownPuzzlesAndPlayersAreNotFound(): void
    {
        $browser = $this->browser();

        foreach (['/en/puzzle/018d0003-0000-0000-0000-00000000ffff/photos', '/en/player-profile/018d0000-0000-0000-0000-00000000ffff/photos', '/en/puzzle/not-a-uuid/photos'] as $url) {
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $url);
            $browser->request('GET', $url, server: ['HTTP_TURBO_FRAME' => SharedResultPhotosPage::STRIP_FRAME_ID]);
            self::assertResponseStatusCodeSame(404, $url);
            self::assertStringNotContainsString('Content missing', (string) $browser->getResponse()->getContent());
        }

        // Nothing to show: the page says so
        $crawler = $browser->request('GET', '/en/puzzle/' . self::PUZZLE . '/photos');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="result-photos-empty"]'));
    }

    private function seed(): void
    {
        $this->photos(PuzzleSolvingTimeFixture::TIME_45_UNBOXED, 'sarah', 1, true);
        $this->connection()->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_45_UNBOXED]);
        $this->photos(PuzzleSolvingTimeFixture::TIME_37, 'jane', 1, true);
        $this->photos(PuzzleSolvingTimeFixture::TIME_33, 'michael', 1, true);
        $this->photos(PuzzleSolvingTimeFixture::TIME_08, 'john', 3, true);
        $this->photos(self::ADMIN_BEST, 'admin', 1, false);
    }

    /**
     * A cover `<prefix>-cover.jpg` and photos `<prefix>-second.jpg`, `-third`, ... up to `$count` in all
     */
    private function photos(string $timeId, string $prefix, int $count, bool $public): void
    {
        $connection = $this->connection();
        $names = ['cover', 'second', 'third', 'fourth', 'fifth'];
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/p/' . $prefix . '-cover.jpg', 'id' => $timeId]);

        for ($position = 2; $position <= $count; $position++) {
            $connection->executeStatement(
                'INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, upload_metadata, created_at) VALUES (gen_random_uuid(), :id, :path, :position, NULL, ' . TestClock::SQL_NOW . ')',
                ['id' => $timeId, 'path' => 'players/p/' . $prefix . '-' . $names[$position - 1] . '.jpg', 'position' => $position],
            );
        }

        $connection->executeStatement(
            'INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, :public, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = EXCLUDED.photos_public',
            ['id' => $timeId, 'public' => $public ? 'true' : 'false'],
        );
    }

    private function frame(KernelBrowser $browser, string $url): Crawler
    {
        $crawler = $browser->request('GET', $url, server: ['HTTP_TURBO_FRAME' => SharedResultPhotosPage::STRIP_FRAME_ID]);
        self::assertResponseIsSuccessful($url);
        self::assertCount(1, $crawler->filter('turbo-frame#' . SharedResultPhotosPage::STRIP_FRAME_ID));

        return $crawler;
    }

    /**
     * @return list<string> the tiles' photos in order: `john-second` for players/p/john-second.jpg
     */
    private function tiles(Crawler $crawler): array
    {
        return array_values($crawler->filter('.rp-tile img')->each(static function (Crawler $img): string {
            $matched = preg_match('~/players/p/([a-z0-9-]+)\.jpg$~', (string) $img->attr('src'), $match);
            self::assertSame(1, $matched);

            return $match[1];
        }));
    }

    /**
     * @return array<string, string> time id => the camera's number, of the leaderboard rows that have one
     */
    private function cameras(Crawler $crawler): array
    {
        $cameras = [];

        foreach ($crawler->filter('[data-testid="result-photos-count"]') as $badge) {
            $row = new Crawler($badge)->closest('tr');
            self::assertNotNull($row);
            self::assertSame(1, preg_match('~/en/result/([0-9a-f-]{36})~', (string) $row->filter('a[href*="/en/result/"]')->attr('href'), $match));
            $timeId = $match[1];
            $cameras[$timeId] = trim((string) new Crawler($badge)->filter('[aria-hidden="true"]')->last()->text());
        }

        return $cameras;
    }

    private function varyHeader(KernelBrowser $browser): string
    {
        return str_contains((string) $browser->getResponse()->headers->get('Vary'), 'Turbo-Frame') ? 'Vary' : 'no Vary';
    }

    private function browser(): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $browser->disableReboot();

        return $browser;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
