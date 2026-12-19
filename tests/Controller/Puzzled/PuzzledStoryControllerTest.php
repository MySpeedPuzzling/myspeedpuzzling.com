<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Puzzled;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\Puzzled\RecapColourChip;
use SpeedPuzzling\Web\Services\Puzzled\JigsawGeometry;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use SpeedPuzzling\Web\Tests\TestDouble\PuzzledCoversHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The Puzzled 2026 story page (docs/features/puzzled-2026.md "The story page"): which slides each tier tells, a slide
 * whose fact is missing is not there at all, and an admin's preview offers nothing to share.
 */
final class PuzzledStoryControllerTest extends WebTestCase
{
    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testAFullYear(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'storyfull', name: 'Fiona Full');
        $friendId = YearRecapSeeding::player($this->database, 'storyfriend', name: 'Fred Friend');

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_1500_01] as $k => $puzzleId) {
            YearRecapSeeding::result($this->database, $playerId, $puzzleId, sprintf('2026-0%d-1%d 10:00:00', $k + 1, $k), seconds: 2000 + $k * 300);
        }
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_03, '2026-07-01 10:00:00', team: [$friendId]);
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_03, '2026-08-01 10:00:00', competitionId: CompetitionFixture::COMPETITION_WJPC_2024);
        YearRecapSeeding::colours($this->database, PuzzleFixture::PUZZLE_500_01, [['hex' => '#3366cc', 'share' => 0.5, 'family' => 'blue']], ['blue' => 0.5]);

        $crawler = $this->adminPreviewOf('storyfull');

        self::assertSame(
            ['intro', 'pieces', 'hours', 'calendar', 'colours', 'first_last', 'biggest', 'speed', 'together', 'last_piece', 'community', 'share'],
            self::slides($crawler),
        );
        // One progress bar per slide
        self::assertCount(12, $crawler->filter('.pz-bars i'));
        self::assertStringContainsString('Fred Friend', $crawler->filter('[data-testid="puzzled-slide-together"]')->text());
        // The emblem, or the plain disc of a personality that ships without one - never a broken image
        self::assertCount(1, $crawler->filter('[data-testid="puzzled-slide-last_piece"] .pz-emblem'));
        // ...and why: what a personality is (the player's own number with it - GetYearRecapTest)
        self::assertSame(
            'Picked from your year: the habit where you stood out most among puzzlers.',
            $crawler->filter('[data-testid="puzzled-slide-last_piece"] .pz-why-what')->text(),
        );
        // The guess: three "about" answers, one right
        self::assertCount(3, $crawler->filter('[data-testid="puzzled-slide-pieces"] [data-correct]'));
        self::assertCount(1, $crawler->filter('[data-testid="puzzled-slide-pieces"] [data-correct="1"]'));
        self::assertIntroIsAJigsaw($crawler);
    }

    /**
     * Private co-puzzlers the viewer may not see are counted together, never listed as "a puzzler, a puzzler"; an
     * event known only to its year prints the year, one known to its month the month - never a day
     */
    public function testTogetherCountsMaskedPeopleAndPrintsNoInventedDay(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'storymask');
        $visible = YearRecapSeeding::player($this->database, 'storyvera', name: 'Vera Visible');
        $hidden = [
            YearRecapSeeding::player($this->database, 'storyhid1', private: true, name: 'Hidden One'),
            YearRecapSeeding::player($this->database, 'storyhid2', private: true, name: 'Hidden Two'),
        ];

        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2026-02-02 10:00:00', team: [$visible]);
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_02, '2026-03-03 10:00:00', team: [$hidden[0]]);
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_01, '2026-04-04 10:00:00', team: [$hidden[1]]);
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_02, '2026-01-01 00:00:00', competitionId: CompetitionFixture::COMPETITION_WJPC_2024, precision: 'year');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_03, '2026-03-01 00:00:00', competitionId: CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024, precision: 'month');

        $together = $this->adminPreviewOf('storymask')->filter('[data-testid="puzzled-slide-together"]');
        $text = $together->text();

        self::assertStringContainsString('Most often with Vera Visible, then 2 more puzzlers.', $text);
        self::assertStringNotContainsString('Hidden', $text);
        // One plain piece stands for both of them
        self::assertCount(2, $together->filter('.pz-avs span'));

        $tickets = $together->filter('.pz-tix div')->each(static fn (Crawler $ticket): string => $ticket->text());
        self::assertCount(2, $tickets);
        $byName = array_combine(array_map(static fn (string $ticket): string => str_contains($ticket, 'WJPC') ? 'year' : 'month', $tickets), $tickets);
        self::assertStringContainsString('2026 ·', $byName['year']);
        self::assertStringNotContainsString('January', $byName['year']);
        self::assertStringContainsString('March ·', $byName['month']);
        self::assertDoesNotMatchRegularExpression('/\b1\b.*March|March \d/', $byName['month']);
    }

    public function testAMissingFactSkipsItsSlide(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'storyplain');

        // Five solos, nobody else, no colour analysis, no time at all (unfinished results carry no time either)
        foreach ([PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_1000_03, PuzzleFixture::PUZZLE_1000_04, PuzzleFixture::PUZZLE_1000_05] as $k => $puzzleId) {
            YearRecapSeeding::result($this->database, $playerId, $puzzleId, sprintf('2026-0%d-05 10:00:00', $k + 1), seconds: null);
        }

        $slides = self::slides($this->adminPreviewOf('storyplain'));

        foreach (['colours', 'together', 'hours', 'speed'] as $missing) {
            self::assertNotContains($missing, $slides, "{$missing} has no facts");
        }
        self::assertContains('pieces', $slides);
        self::assertContains('calendar', $slides);
    }

    /**
     * The colour slide: the covers sorted by colour as ONE picture (puzzled_mosaic) - the markup names no puzzle; chips
     * in clean family swatches; a picture gone secret since makes the old picture URL a 404 and the story hands out a
     * new one without it
     */
    public function testTheColourSlideShowsTheMosaicPictureAndNoPuzzle(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'storycolours');

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_1500_01] as $k => $puzzleId) {
            YearRecapSeeding::result($this->database, $playerId, $puzzleId, sprintf('2026-0%d-1%d 10:00:00', $k + 1, $k));
        }
        YearRecapSeeding::colours($this->database, PuzzleFixture::PUZZLE_500_01, [['hex' => '#3366cc', 'share' => 0.5, 'family' => 'blue']], ['blue' => 0.5]);
        YearRecapSeeding::colours($this->database, PuzzleFixture::PUZZLE_500_02, [['hex' => '#d9a520', 'share' => 0.6, 'family' => 'yellow']], ['yellow' => 0.6]);

        $slide = $this->adminPreviewOf('storycolours')->filter('[data-testid="puzzled-slide-colours"]');
        self::assertCount(1, $slide);
        self::assertStringContainsString('Every puzzle of your year, sorted by colour.', $slide->text());
        // The family's clean swatch, never the covers' muddy colour
        self::assertStringContainsString('background:' . RecapColourChip::SWATCHES['yellow'], $slide->html());
        self::assertStringNotContainsString('#d9a520', $slide->html());

        $url = (string) $slide->filter('[data-testid="puzzled-mosaic"] img')->attr('src');
        self::assertMatchesRegularExpression('~^/en/puzzled/2026/mosaic/' . $playerId . '/[0-9a-f]{16}\.webp$~', $url);

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_01] as $puzzleId) {
            self::assertStringNotContainsString($puzzleId, $slide->html(), 'the mosaic is one picture - its markup names no puzzle');
        }

        $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('image/webp', $this->browser->getResponse()->headers->get('Content-Type'));
        self::assertTrue($this->browser->getResponse()->headers->hasCacheControlDirective('no-store'));

        // A picture goes secret: the old picture is no more, the story's new URL is another one
        $this->database->executeStatement("UPDATE puzzle SET hide_image_until = '2099-01-01' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_02]);
        $this->browser->request('GET', $url);
        self::assertResponseStatusCodeSame(404);

        $newUrl = (string) $this->adminPreviewOf('storycolours')->filter('[data-testid="puzzled-mosaic"] img')->attr('src');
        self::assertNotSame($url, $newUrl);
        $this->browser->request('GET', $newUrl);
        self::assertResponseIsSuccessful();
    }

    /**
     * The covers come from the internal image proxy's small rendition; one the proxy cannot give is a tile of its
     * colour, never a failed picture - and that drawing is not kept, so the next view asks again
     */
    public function testTheMosaicFetchesTheCoversFromTheImageProxy(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'storycovers');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2026-01-10 10:00:00');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_02, '2026-02-11 10:00:00');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_01, '2026-03-12 10:00:00');
        YearRecapSeeding::colours($this->database, PuzzleFixture::PUZZLE_500_01, [['hex' => '#3366cc', 'share' => 0.5, 'family' => 'blue']], ['blue' => 0.5]);
        YearRecapSeeding::colours($this->database, PuzzleFixture::PUZZLE_500_02, [['hex' => '#d9a520', 'share' => 0.6, 'family' => 'yellow']], ['yellow' => 0.6]);
        $this->database->executeStatement("UPDATE puzzle SET image = 'puzzles/storycovers-blue.jpg' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_01]);
        $this->database->executeStatement('UPDATE puzzle SET image = :image WHERE id = :id', ['image' => 'puzzles/' . PuzzledCoversHttpMock::MISSING . '.jpg', 'id' => PuzzleFixture::PUZZLE_500_02]);
        $this->database->executeStatement('UPDATE puzzle SET image = :image WHERE id = :id', ['image' => 'puzzles/' . PuzzledCoversHttpMock::PLACEHOLDER . '.jpg', 'id' => PuzzleFixture::PUZZLE_1000_01]);

        $url = (string) $this->adminPreviewOf('storycovers')->filter('[data-testid="puzzled-mosaic"] img')->attr('src');
        self::assertNotSame('', $url);

        PuzzledCoversHttpMock::reset();
        $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('image/webp', $this->browser->getResponse()->headers->get('Content-Type'));

        $urls = PuzzledCoversHttpMock::urls();
        sort($urls);
        self::assertCount(3, $urls);
        self::assertStringEndsWith('/preset:puzzle_large/plain/puzzles/' . PuzzledCoversHttpMock::MISSING . '.jpg', $urls[0]);
        self::assertStringEndsWith('/preset:puzzle_large/plain/puzzles/' . PuzzledCoversHttpMock::PLACEHOLDER . '.jpg', $urls[1]);
        self::assertStringEndsWith('/preset:puzzle_large/plain/puzzles/storycovers-blue.jpg', $urls[2]);

        // Not kept with a cover missing (the 404 and the dev proxy's "?" picture): the next view fetches again
        PuzzledCoversHttpMock::reset();
        $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertCount(3, PuzzledCoversHttpMock::urls());
    }

    /**
     * "1 day and 6 hours", never "1 days and 6 hours" - and no "and 0 hours"
     */
    public function testTheHoursSlideCountsDaysAndHours(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'storyhours');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_01, '2026-02-02 10:00:00', seconds: 30 * 3600);
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_02, '2026-03-03 10:00:00', seconds: 3600);
        $dayOnly = YearRecapSeeding::player($this->database, 'storyday');
        YearRecapSeeding::result($this->database, $dayOnly, PuzzleFixture::PUZZLE_1000_01, '2026-02-02 10:00:00', seconds: 48 * 3600);

        self::assertStringContainsString('That is 1 day and 7 hours,', $this->adminPreviewOf('storyhours')->filter('[data-testid="puzzled-slide-hours"]')->text());
        self::assertStringContainsString('That is 2 days, if you', $this->adminPreviewOf('storyday')->filter('[data-testid="puzzled-slide-hours"]')->text());
    }

    public function testAShortYear(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'storyshort');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2026-02-02 10:00:00');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_02, '2026-03-03 10:00:00');

        $slides = self::slides($this->adminPreviewOf('storyshort'));

        self::assertSame('intro', $slides[0]);
        self::assertContains('pieces', $slides);
        self::assertContains('see_you', $slides);
        self::assertNotContains('last_piece', $slides);
        self::assertSame('share', $slides[count($slides) - 1]);
    }

    /**
     * The header's round picture is the owner's own: their photo, else their country's flag, the piece only without
     * either
     */
    public function testTheHeaderShowsTheOwnersAvatarElseTheirFlagElseThePiece(): void
    {
        foreach (['storyphoto', 'storyflag', 'storyplain'] as $code) {
            $playerId = YearRecapSeeding::player($this->database, $code);
            YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2026-02-02 10:00:00');
        }
        $this->database->executeStatement("UPDATE player SET avatar = 'avatars/storyphoto.jpg', country = 'de' WHERE code = 'storyphoto'");
        $this->database->executeStatement("UPDATE player SET country = 'cz' WHERE code = 'storyflag'");

        $photo = $this->adminPreviewOf('storyphoto')->filter('.pz-top .pz-av');
        self::assertStringContainsString('avatars/storyphoto.jpg', (string) $photo->filter('img')->attr('src'));

        $flag = $this->adminPreviewOf('storyflag')->filter('.pz-top .pz-av');
        self::assertMatchesRegularExpression('~/build/images/cz(\.[0-9a-f]+)?\.svg$~', (string) $flag->filter('img')->attr('src'));

        $plain = $this->adminPreviewOf('storyplain')->filter('.pz-top .pz-av');
        self::assertCount(0, $plain->filter('img'));
        self::assertCount(1, $plain->filter('svg'));
    }

    public function testASingleYear(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'storysingle');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_01, '2026-05-05 10:00:00', seconds: 5400);

        self::assertSame(['intro', 'single', 'hours', 'see_you', 'community', 'share'], self::slides($this->adminPreviewOf('storysingle')));
    }

    /**
     * A year without a solve yet is the community tier (Jan 2026-12-19, for the App Store's in-app event; it had no story
     * before): the community's year and an invitation - there is still time, every puzzle added by the freeze fills the
     * story in. The Hub card says so, the menu row is there, the share step offers the community's card (nothing of
     * the player to draw) and no public page switch. Unfinished, suspicious and last year's results are no solve of the year. The
     * first solve shows at once - a recap is computed again when the player added a result after it, not a day later.
     */
    public function testAYearWithoutASolveIsTheCommunityTierUntilTheFirstSolve(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'storynone');
        $this->database->executeStatement("UPDATE player SET user_id = 'test|storynone' WHERE id = :id", ['id' => $playerId]);
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_01, '2026-05-05 10:00:00', seconds: null, piecesPlaced: 300);
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_01, '2026-06-05 10:00:00', seconds: 900, suspicious: true);
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_01, '2025-06-05 10:00:00', seconds: 5400);

        // An admin's preview shows what the player gets, without the way to add a puzzle
        $crawler = $this->adminPreviewOf('storynone');
        self::assertSame(['intro', 'community', 'invite', 'share'], self::slides($crawler));
        self::assertCount(0, $crawler->filter('[data-testid="puzzled-invite-add"]'));

        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        TestingLogin::asPlayer($this->browser, $playerId);

        $crawler = $this->browser->request('GET', '/en/puzzled/2026');
        self::assertResponseIsSuccessful();
        self::assertSame(['intro', 'community', 'invite', 'share'], self::slides($crawler));
        self::assertStringContainsString("There's still time", $crawler->filter('[data-slide="invite"]')->text());
        self::assertCount(1, $crawler->filter('[data-testid="puzzled-invite-add"]'));
        self::assertCount(0, $crawler->filter('[data-testid="puzzled-invite-sign-in"]'));
        self::assertStoryOffersTheCommunityCard($crawler, (string) $this->browser->getResponse()->getContent(), ['storynone', 'Storynone']);

        $crawler = $this->browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString("No puzzle finished in 2026 yet?", $crawler->filter('[data-testid="puzzled-entry-hub"]')->text());
        self::assertCount(1, $crawler->filter('a[data-testid="menu-puzzled"]'));

        // No public page for a year without a solve
        $this->browser->request('POST', '/en/puzzled/2026/public-page', ['enabled' => '1'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseStatusCodeSame(404);

        // The first solve of the year - added after the recap was computed: the story tells it at once
        $resultId = YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_01, '2026-07-05 10:00:00', seconds: 5400);
        $this->database->executeStatement(
            "UPDATE puzzle_solving_time SET tracked_at = (SELECT computed_at FROM player_year_recap WHERE player_id = :playerId AND year = 2026) + INTERVAL '1 second' WHERE id = :id",
            ['playerId' => $playerId, 'id' => $resultId],
        );

        $crawler = $this->browser->request('GET', '/en/puzzled/2026');
        self::assertResponseIsSuccessful();
        self::assertSame(['intro', 'single', 'hours', 'see_you', 'community', 'share'], self::slides($crawler));

        $crawler = $this->browser->request('GET', '/en/hub');
        self::assertStringContainsString('Your year in puzzles, in one short story.', $crawler->filter('[data-testid="puzzled-entry-hub"]')->text());
    }

    /**
     * A guest gets the community's year at the same URL (Jan 2026-12-19): nobody's facts, the community's card, no QR, and the
     * invitation to sign in for their own - the web's sign-in, the apps' "Sign in to continue" page, both back here
     */
    public function testAGuestWatchesTheCommunitysYear(): void
    {
        $crawler = $this->browser->request('GET', '/en/puzzled/2026');
        self::assertResponseIsSuccessful();
        $response = $this->browser->getResponse();
        self::assertSame('noindex', $response->headers->get('X-Robots-Tag'));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertTrue($response->headers->hasCacheControlDirective('private'));

        self::assertSame(['intro', 'community', 'invite', 'share'], self::slides($crawler));
        self::assertStringContainsString("This was our community's", $crawler->filter('[data-slide="intro"]')->text());
        self::assertSame('Puzzled 2026', trim($crawler->filter('.pz-who')->text()));
        self::assertCount(0, $crawler->filter('.pz-top .pz-av img'));
        self::assertCount(0, $crawler->filter('[data-testid="puzzled-invite-add"], .pz-qr'));
        self::assertStringNotContainsString('player-profile', (string) $response->getContent());
        self::assertStoryOffersTheCommunityCard($crawler, (string) $response->getContent(), []);

        // The card itself, cookieless as the apps' share bridge asks for it: shared-cacheable, the same for everybody
        $story = (string) $crawler->filter('[data-testid="puzzled-share"]')->attr('data-puzzled-share-image-url-value');
        $this->browser->getCookieJar()->clear();
        $this->browser->request('GET', $story);
        self::assertResponseIsSuccessful();
        self::assertSame('image/jpeg', $this->browser->getResponse()->headers->get('Content-Type'));
        self::assertTrue($this->browser->getResponse()->headers->hasCacheControlDirective('public'));

        $signIn = (string) $crawler->filter('[data-testid="puzzled-invite-sign-in"]')->attr('href');
        self::assertSame('/login', parse_url($signIn, PHP_URL_PATH));
        parse_str((string) parse_url($signIn, PHP_URL_QUERY), $query);
        self::assertSame('/en/puzzled/2026', $query['return'] ?? null);

        $crawler = $this->browser->request('GET', '/en/puzzled/2026', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);
        self::assertResponseIsSuccessful();
        $signIn = (string) $crawler->filter('[data-testid="puzzled-invite-sign-in"]')->attr('href');
        parse_str((string) parse_url($signIn, PHP_URL_QUERY), $query);
        self::assertSame('/en/puzzled/2026', $query['return'] ?? null);
        self::assertStringNotContainsString('/login', (string) parse_url($signIn, PHP_URL_PATH));
    }

    /**
     * The share step of a guest and of a year without a solve offers the community's card (Jan 2026-12-19): unsigned
     * URLs of nobody's card in Light, Dark (the default) and Colour - never "From my puzzles" - no public page switch,
     * and nothing of the viewer (no player id, code or name) anywhere in its markup
     *
     * @param list<string> $viewerTraces
     */
    private static function assertStoryOffersTheCommunityCard(Crawler $crawler, string $html, array $viewerTraces): void
    {
        $share = $crawler->filter('[data-testid="puzzled-share"]');
        self::assertCount(1, $share);
        self::assertMatchesRegularExpression('~^https?://[^/]+/en/puzzled/2026/community-card/story/dark/[0-9a-f]{16}\.jpg$~', (string) $share->attr('data-puzzled-share-image-url-value'));
        self::assertStringNotContainsString('/puzzled/2026/card/', $html);
        self::assertCount(0, $crawler->filter('[data-testid="puzzled-public-switch"]'));
        self::assertSame(['light', 'dark', 'colour'], $crawler->filter('[data-testid="puzzled-card-styles"] input[name="puzzled-card-style"]')->each(static fn (Crawler $chip): string => (string) $chip->attr('value')));

        $section = (string) $share->html();
        foreach ($viewerTraces as $trace) {
            self::assertStringNotContainsString($trace, $section, "The community's share step shows the viewer's {$trace}");
        }
    }

    /**
     * An admin's preview shows the previewed player's card and style chips read-only (Jan 2026-12-09) - no Share,
     * Save or Copy, no phone code; the card itself is the player's signed card, the same bytes for whoever asks
     */
    public function testTheAdminPreviewShowsTheCardButNothingToShare(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'storypreview');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_1000_01, '2026-05-05 10:00:00', seconds: 5400);

        $crawler = $this->adminPreviewOf('storypreview');

        self::assertCount(1, $crawler->filter('[data-testid="puzzled-admin-preview"]'));
        $share = $crawler->filter('[data-testid="puzzled-share"]');
        self::assertCount(1, $share);
        self::assertGreaterThan(1, $crawler->filter('[data-testid="puzzled-card-styles"] input[type=radio]')->count());
        self::assertCount(1, $crawler->filter('[data-testid="puzzled-share-preview-note"]'));
        self::assertCount(0, $crawler->filter('[data-puzzled-share-target="share"], [data-puzzled-share-target="save"], [data-puzzled-share-target="copyImage"], [data-puzzled-share-target="copyLink"]'));
        self::assertCount(0, $crawler->filter('.pz-qr'));

        $url = (string) $share->attr('data-puzzled-share-image-url-value');
        self::assertStringContainsString('/puzzled/2026/card/story/', $url);

        $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->browser->getResponse()->headers->hasCacheControlDirective('public'));

        // Without the admin's session (the apps' share bridge fetches without cookies) the signature alone opens it
        self::ensureKernelShutdown();
        $this->browser = self::createClient();
        $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();
    }

    public function testTheOwnStoryHasTheShareButtonsAndThePhoneCode(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/puzzled/2026');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="puzzled-admin-preview"]'));
        $share = $crawler->filter('[data-testid="puzzled-share"]');
        self::assertCount(1, $share);
        // The viewer's own signed Story card - the apps' share bridge downloads it without cookies
        self::assertMatchesRegularExpression('~^https?://[^/]+/en/puzzled/2026/card/story/(light|dark|colour|covers)/[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{32}\.(png|jpg)$~', (string) $share->attr('data-puzzled-share-image-url-value'));
        self::assertCount(1, $crawler->filter('.pz-qr svg'));
        self::assertSame('share', self::slides($crawler)[count(self::slides($crawler)) - 1]);
        // No white flash: the background is there before any stylesheet
        self::assertStringContainsString('<html lang="en" style="background:#0c0e15">', (string) $this->browser->getResponse()->getContent());
    }

    /**
     * A card URL handed out before the owner went private never shows their name again - not even from the kept file
     */
    public function testAnOldCardIsGoneOnceTheOwnerGoesPrivate(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $url = (string) $this->browser->request('GET', '/en/puzzled/2026')
            ->filter('[data-testid="puzzled-share"]')
            ->attr('data-puzzled-share-image-url-value');

        $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET is_private = true WHERE id = :id',
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );

        $this->browser->request('GET', $url);
        self::assertResponseStatusCodeSame(404);
    }

    private function adminPreviewOf(string $code): Crawler
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $this->browser->request('GET', '/en/puzzled/2026?as=' . $code);
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * The intro's mosaic: 12 tiles, each its own jigsaw piece - clipped by its cell of the same grid as the seams
     * (JigsawGeometry, seed 11), its box the cell plus room for the knobs - never a square with knobs drawn over it
     */
    private static function assertIntroIsAJigsaw(Crawler $crawler): void
    {
        $geometry = new JigsawGeometry();
        $edges = $geometry->edges(4, 3, 11);
        $tiles = $crawler->filter('[data-testid="puzzled-slide-intro"] .pz-mos svg.pz-tile');
        // The background is drawn, never pictures the phone blurs itself (the iPhone app's crash loop, 2026-12-17)
        self::assertCount(1, $crawler->filter('[data-testid="puzzled-slide-intro"] .pz-wash.pz-wash--glow'));
        self::assertCount(0, $crawler->filter('[data-testid="puzzled-slide-intro"] .pz-wash img'));
        self::assertCount(12, $tiles);

        foreach ($tiles as $n => $tile) {
            $piece = new Crawler($tile);
            $c = $n % 4;
            $r = intdiv($n, 4);
            self::assertSame($geometry->cell($c, $r, 4, 3, $edges), $piece->filter('[id^="pz-intro-piece-"] path')->attr('d'), "tile {$n}");
            self::assertSame(sprintf('%d %d 160 160', $c * 100 - 30, $r * 100 - 30), $piece->attr('viewBox'), "tile {$n}");
            self::assertGreaterThan(0, $piece->filter('g[clip-path] rect, g[clip-path] image')->count(), "tile {$n}");
        }

        self::assertSame($geometry->gridLines(4, 3, $edges), $crawler->filter('[data-testid="puzzled-slide-intro"] .pz-mos-seams path')->attr('d'));
    }

    /**
     * @return list<string>
     */
    private static function slides(Crawler $crawler): array
    {
        return $crawler->filter('[data-slide]')->each(static fn (Crawler $slide): string => (string) $slide->attr('data-slide'));
    }
}
