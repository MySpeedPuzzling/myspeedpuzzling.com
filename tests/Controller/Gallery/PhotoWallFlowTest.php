<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Gallery;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\SharePhotoWall;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\OneThingPageAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;
use Twig\Environment;

/**
 * "Share my photos" end to end (docs/features/galleries.md §10.3 G1 acceptance): the owner's page, the `/g/` link, the
 * gallery page, the one 404 page, a private player's warning, the Paused state and the entry points.
 *
 * Seeded photos shown to others: TIME_08 (John, three), TIME_37 (Jane - private - one).
 */
final class PhotoWallFlowTest extends WebTestCase
{
    use OneThingPageAssertions;

    private const string JOHN = PlayerFixture::PLAYER_REGULAR;
    private const string JANE = PlayerFixture::PLAYER_PRIVATE;
    private const string MICHAEL = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string MEMBER = PlayerFixture::PLAYER_WITH_STRIPE;

    public function testAGuestOpensThePublicPlayersLinkOnAPageNoSearchEngineNorAnalyticsSees(): void
    {
        $browser = $this->browser();
        // Empty in the test environment - set, so "no analytics" cannot pass by itself
        self::getContainer()->get(Environment::class)->addGlobal('ga_tracking', 'G-TESTING');
        $this->seed();

        TestingLogin::asPlayer($browser, self::JOHN);
        $page = $this->page($browser, '/en/share-my-photos');
        self::assertStringContainsString('Not shared yet', $page->filter('[data-testid="photo-wall-sharing"]')->text());
        self::assertStringContainsString('3 photos', $page->filter('[data-testid="photo-wall-sharing"]')->text());
        self::assertStringContainsString('Every photo you show to others later joins it too.', $page->filter('[data-testid="photo-wall-note"]')->text());
        self::assertSame(['john-cover', 'john-second', 'john-third'], self::tiles($page->filter('[data-testid="photo-wall-preview"]')));
        self::assertNoStore($browser);

        $page = $this->submit($browser, $page, 'photo-wall-share');
        self::assertStringContainsString('Your photos are shared by link.', (string) $browser->getResponse()->getContent());
        $token = $this->token(self::JOHN);
        self::assertSame('http://localhost/g/' . $token, $page->filter('[data-testid="photo-wall-link"]')->attr('value'));
        self::assertCount(1, $page->filter('[data-controller="share-link"]'), 'Share - the system sheet from a live tap');
        self::assertCount(1, $page->filter('[data-testid="photo-wall-copy"]'));

        // The owner on the page: what a guest sees, plus the bar
        $owners = $this->open($browser, $token);
        self::assertStringContainsString('Anyone with the link sees this page just as you do.', $owners->filter('[data-testid="gallery-owner-bar"]')->text());
        $ownersCard = $owners->filter('meta[property="og:image"]')->attr('content');

        $browser->getCookieJar()->clear();
        $browser->request('GET', '/g/' . $token, server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        self::assertResponseStatusCodeSame(302);
        self::assertSame('/en/gallery/' . $token, $browser->getResponse()->headers->get('Location'));
        self::assertLinkHeaders($browser);

        $crawler = $this->open($browser, $token);
        $html = (string) $browser->getResponse()->getContent();
        self::assertSame(['john-cover', 'john-second', 'john-third'], self::tiles($crawler));
        self::assertCount(0, $crawler->filter('[data-testid="gallery-owner-bar"]'));
        self::assertSame('Puzzle photos by John Doe', trim($crawler->filter('h1')->text()));
        self::assertLinkHeaders($browser);
        self::assertSame('noindex, nofollow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertCount(0, $crawler->filter('link[rel="canonical"], link[rel="alternate"][hreflang], script[type="application/ld+json"]'));
        self::assertStringNotContainsString('data-analytics-tracking-id-value', $html);
        self::assertStringNotContainsString('G-TESTING', $html);
        self::assertSame('summary_large_image', $crawler->filter('meta[name="twitter:card"]')->attr('content'));
        self::assertSame('1200', $crawler->filter('meta[property="og:image:width"]')->attr('content'));
        self::assertMatchesRegularExpression('~^http://localhost/g/' . $token . '/card-[0-9a-f]{16}\.jpg$~', (string) $crawler->filter('meta[property="og:image"]')->attr('content'));
        self::assertSame($ownersCard, $crawler->filter('meta[property="og:image"]')->attr('content'), 'The card is the same for every viewer');
        self::assertCount(1, $crawler->filter('[data-controller="share-link"]'), 'A guest with the link shares it on');
        self::assertCount(1, $crawler->filter('a[href="/en/player-profile/' . self::JOHN . '"]'), 'A public owner: the way to the profile');
        self::assertTokenOnlyInGalleryUrls($html, $token);

        // A signed-in viewer's page (account menu, members modal…) carries it nowhere else either
        TestingLogin::asPlayer($browser, self::MICHAEL);
        $this->open($browser, $token);
        self::assertTokenOnlyInGalleryUrls((string) $browser->getResponse()->getContent(), $token);
    }

    public function testEveryLinkIntoAGalleryLoadsTheWholeDocument(): void
    {
        $browser = $this->browser();
        $this->seed();
        TestingLogin::asPlayer($browser, self::JOHN);
        $this->submit($browser, $this->page($browser, '/en/share-my-photos'), 'photo-wall-share');
        $token = $this->token(self::JOHN);

        // A page loading GA must never open a gallery with Turbo: gtag stays loaded in the document and the history
        // change would report the token (§3.4) - every link there reloads, and the gallery pages ask for a reload too
        $pages = [
            '/en/share-my-photos' => $this->page($browser, '/en/share-my-photos'),
            '/en/my-galleries' => $this->page($browser, '/en/my-galleries'),
        ];
        $links = 0;

        foreach ($pages as $url => $page) {
            $page->filter('a[href*="' . $token . '"]')->each(static function (Crawler $link) use ($url, &$links): void {
                $links++;
                self::assertSame('false', $link->attr('data-turbo'), $url . ': ' . $link->attr('href'));
            });
        }

        self::assertGreaterThan(0, $links);
        // …and no Turbo visit out of it either: Back from a page that loaded GA meanwhile would report the token
        $gallery = $this->open($browser, $token);
        self::assertCount(1, $gallery->filter('meta[name="turbo-visit-control"][content="reload"]'));
        self::assertSame('false', $gallery->filter('body')->attr('data-turbo'));
        self::assertCount(0, $gallery->filter('[data-turbo="true"]'), 'Nothing turns Turbo back on inside it');

        $browser->getCookieJar()->clear();
        $gone = $browser->request('GET', '/g/' . str_repeat('A', 22));
        self::assertCount(1, $gone->filter('meta[name="turbo-visit-control"][content="reload"]'));
        self::assertSame('false', $gone->filter('body')->attr('data-turbo'));
        self::assertCount(0, $gone->filter('[data-turbo="true"]'));

        // Pages with GA keep Turbo
        self::assertNull($this->page($browser, '/en/hub')->filter('body')->attr('data-turbo'));

        // The apps load no GA: their gallery page stays a Turbo visit like every other (a reload would blink)
        $app = ['HTTP_USER_AGENT' => 'MySpeedPuzzling iOS/1.1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button auth-state top-bar nav-badges]'];
        $native = $browser->request('GET', '/en/gallery/' . $token, server: $app);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $native->filter('meta[name="turbo-visit-control"]'));
        self::assertNull($native->filter('body')->attr('data-turbo'));
    }

    public function testAResetMakesTheOldLinkTheOne404PageWithNoStore(): void
    {
        $browser = $this->browser();
        $this->seed();
        TestingLogin::asPlayer($browser, self::JOHN);
        $page = $this->submit($browser, $this->page($browser, '/en/share-my-photos'), 'photo-wall-share');
        $old = $this->token(self::JOHN);

        $this->submit($browser, $page, 'photo-wall-reset');
        $new = $this->token(self::JOHN);
        self::assertNotSame($old, $new);

        $browser->getCookieJar()->clear();
        $gone = $this->gone($browser, '/g/' . $old);
        self::assertSame($gone, $this->gone($browser, '/en/gallery/' . $old));
        self::assertSame($gone, $this->gone($browser, '/g/' . str_repeat('A', 22)), 'An unknown link: the same page');
        $this->open($browser, $new);

        // Signed in, the page does not offer to sign in
        TestingLogin::asPlayer($browser, self::MICHAEL);
        $crawler = $browser->request('GET', '/g/' . $old);
        self::assertResponseStatusCodeSame(404);
        self::assertCount(0, $crawler->filter('[data-testid="gallery-link-gone-sign-in"]'));
        // A stopped or Paused link may work again: the 404 page passes its token on to no other page either
        $browser->request('GET', '/en/gallery/' . $old);
        self::assertTokenOnlyInGalleryUrls((string) $browser->getResponse()->getContent(), $old);
        $browser->getCookieJar()->clear();
        $browser->request('GET', '/en/gallery/' . $old);
        self::assertTokenOnlyInGalleryUrls((string) $browser->getResponse()->getContent(), $old);
    }

    public function testAStopAndShareAgainGiveANewLinkUnlessTheOldOneIsChosen(): void
    {
        $browser = $this->browser();
        $this->seed();
        TestingLogin::asPlayer($browser, self::JOHN);
        $page = $this->submit($browser, $this->page($browser, '/en/share-my-photos'), 'photo-wall-share');
        $first = $this->token(self::JOHN);

        $page = $this->submit($browser, $page, 'photo-wall-stop');
        self::assertStringContainsString('Sharing stopped', $page->filter('[data-testid="photo-wall-sharing"]')->text());
        self::assertSame('Share with a new link', trim($page->filter('[data-testid="photo-wall-share"]')->text()));
        $bar = $this->open($browser, $first)->filter('[data-testid="gallery-owner-bar"]');
        self::assertStringContainsString("The link doesn't work right now, so only you see this page.", $bar->text(), 'The owner on their stopped page');
        $this->goneForAGuest($browser, '/g/' . $first, self::JOHN);

        $page = $this->submit($browser, $this->page($browser, '/en/share-my-photos'), 'photo-wall-share');
        $second = $this->token(self::JOHN);
        self::assertNotSame($first, $second);

        $page = $this->submit($browser, $page, 'photo-wall-stop');
        $this->submit($browser, $page, 'photo-wall-use-old-link');
        self::assertSame($second, $this->token(self::JOHN));
        $browser->getCookieJar()->clear();
        $this->open($browser, $second);
        $this->gone($browser, '/g/' . $first);
        $browser->request('GET', '/g/' . $first . '/card-0000000000000000.jpg');
        self::assertResponseStatusCodeSame(404, 'An old link has no card either');
    }

    public function testAPrivatePlayerSharesOnlyAfterTheWarningReachedFromMyGalleries(): void
    {
        $browser = $this->browser();
        $this->seed();
        TestingLogin::asPlayer($browser, self::JANE);

        // The way in: the menu's My galleries → the wall's card
        $profile = $this->page($browser, '/en/my-galleries');
        self::assertCount(1, $profile->filter('a[href="/en/share-my-photos"]'));
        self::assertSame('Not shared', trim($profile->filter('[data-testid="my-galleries-wall-state"]')->text()));

        $page = $this->page($browser, '/en/share-my-photos');
        $button = $page->filter('[data-testid="photo-wall-share"]');
        self::assertSame('#photo-wall-private-warning', $button->attr('data-bs-target'), 'The button opens the warning, never posts');
        $warning = $page->filter('[data-testid="photo-wall-private-warning"]');
        self::assertStringContainsString('Your profile is private. Share your photos by link anyway?', $warning->text());
        self::assertStringContainsString('will see your 1 photo, and every photo you show to others later', $warning->text());
        self::assertSame(['jane-cover'], self::tiles($page->filter('[data-testid="photo-wall-preview"]')), 'The preview = what the link shows');

        // A POST without the confirmation shares nothing
        $browser->request('POST', '/en/share-my-photos/share', ['_token' => $page->filter('[data-testid="photo-wall-private-warning"] input[name="_token"]')->attr('value')]);
        self::assertResponseStatusCodeSame(303);
        $browser->followRedirect();
        self::assertStringContainsString('Please read the warning and confirm it first.', (string) $browser->getResponse()->getContent());
        self::assertNull($this->tokenOrNull(self::JANE));

        $page = $this->submit($browser, $page, 'photo-wall-private-confirm');
        $token = $this->token(self::JANE);
        self::assertCount(1, $page->filter('[data-testid="photo-wall-link"]'));

        // A guest with the link sees her photos and her name, never her profile. Her id is in the addresses of the
        // photos and the avatar she shared (stored as players/<id>/…, avatars/<id>-…) - nowhere else (§3.5)
        $this->connection()->executeStatement('UPDATE player SET avatar = :avatar WHERE id = :id', ['avatar' => 'avatars/' . self::JANE . '-1.jpg', 'id' => self::JANE]);
        $browser->getCookieJar()->clear();
        $crawler = $this->open($browser, $token);
        $html = (string) $browser->getResponse()->getContent();
        self::assertSame(['jane-cover'], self::tiles($crawler));
        self::assertStringContainsString('/plain/avatars/' . self::JANE . '-1.jpg', $html, 'Her avatar, with her id in its address');
        $outsideImages = (string) preg_replace('~/plain/(players/' . self::JANE . '/|avatars/' . self::JANE . '-)~i', '/plain/', $html);
        self::assertStringNotContainsStringIgnoringCase(self::JANE, $outsideImages, 'No player id of a private owner outside her images\' addresses');
        self::assertCount(0, $crawler->filter('a[href*="/player-profile/"]'));
        self::assertCount(0, $crawler->filter('[data-result-url*="/result/"]'), 'No way to her (masked) results');
    }

    public function testTurningPrivateWithALiveLinkPausesItUntilConfirmed(): void
    {
        $browser = $this->browser();
        $this->seed();
        TestingLogin::asPlayer($browser, self::JOHN);
        $this->submit($browser, $this->page($browser, '/en/share-my-photos'), 'photo-wall-share');
        $token = $this->token(self::JOHN);

        // John is no member: no private switch, no notice about it
        self::assertCount(0, $this->page($browser, '/en/settings/privacy')->filter('[data-testid="settings-gallery-links"]'));

        $this->connection()->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::JOHN]);

        $edit = $this->page($browser, '/en/settings/privacy');
        self::assertStringContainsString('1 shared gallery link is paused', $edit->filter('[data-testid="settings-gallery-links"]')->text());
        self::assertSame('Paused', trim($this->page($browser, '/en/my-galleries')->filter('[data-testid="my-galleries-wall-state"]')->text()));
        $this->goneForAGuest($browser, '/g/' . $token, self::JOHN);
        self::assertStringContainsString('the link doesn\'t work until you confirm it', $this->open($browser, $token)->filter('.notice[data-testid="gallery-owner-bar"]')->text(), 'The owner on their Paused page');

        $page = $this->page($browser, '/en/share-my-photos');
        self::assertCount(1, $page->filter('[data-testid="photo-wall-paused"]'));
        self::assertSame('#photo-wall-private-warning', $page->filter('[data-testid="photo-wall-confirm"]')->attr('data-bs-target'));
        $this->submit($browser, $page, 'photo-wall-private-confirm');
        self::assertSame($token, $this->token(self::JOHN), 'Confirmed: the link people have works again');
        self::assertCount(0, $this->page($browser, '/en/settings/privacy')->filter('[data-testid="settings-gallery-links"]'));

        $browser->getCookieJar()->clear();
        $this->open($browser, $token);
    }

    /**
     * Hidden by moderators: the notice instead of every way to share, only "Stop sharing" stays while it is shared
     */
    public function testAHiddenPhotoWallOffersNothingButToStopSharing(): void
    {
        $browser = $this->browser();
        $this->seed();
        TestingLogin::asPlayer($browser, self::JOHN);
        $this->submit($browser, $this->page($browser, '/en/share-my-photos'), 'photo-wall-share');
        $token = $this->token(self::JOHN);
        $this->connection()->executeStatement('UPDATE gallery SET hidden_by_moderators_at = ' . TestClock::SQL_NOW . ' WHERE share_token = :token', ['token' => $token]);

        $page = $this->page($browser, '/en/share-my-photos');
        self::assertSame(['photo-wall-hidden'], $page->filter('.notice')->extract(['data-testid']));
        self::assertCount(0, $page->filter('[data-testid="photo-wall-sharing"]'));
        self::assertStringNotContainsString($token, $page->html());
        self::assertSame('Hidden by moderators', trim($this->page($browser, '/en/my-galleries')->filter('[data-testid="my-galleries-wall-state"]')->text()));

        $this->submit($browser, $page, 'photo-wall-stop');
        self::assertCount(0, $this->page($browser, '/en/share-my-photos')->filter('[data-testid="photo-wall-stop"], [data-testid="photo-wall-share"]'));

        // Shown again by moderators: still nobody else's
        $this->connection()->executeStatement('UPDATE gallery SET hidden_by_moderators_at = NULL WHERE share_token = :token', ['token' => $token]);
        $this->goneForAGuest($browser, '/g/' . $token, self::JOHN);
    }

    public function testAMemberSeesNextToThePrivateSwitchWhichLinksWouldStop(): void
    {
        $browser = $this->browser();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SharePhotoWall(self::MEMBER));
        TestingLogin::asPlayer($browser, self::MEMBER);

        $page = $this->page($browser, '/en/settings/privacy');
        self::assertStringContainsString('1 gallery link you share stops working until you confirm it.', $page->filter('[data-testid="settings-ask"]')->text(), 'The question before turning private');

        // Once it is private, the row leads to the links that wait
        $notice = $page->filter('[data-testid="settings-gallery-links"]');
        self::assertSame('/en/my-galleries', $notice->attr('href'));
        self::assertNotNull($notice->closest('.d-none'));
    }

    public function testShareMyPhotosSitsOnTheOwnPhotosOnlyAndMyGalleriesInTheMenu(): void
    {
        $browser = $this->browser();
        $this->seed();

        TestingLogin::asPlayer($browser, self::JOHN);
        $own = $this->page($browser, '/en/player-profile/' . self::JOHN);
        self::assertSame('/en/share-my-photos', $own->filter('[data-testid="result-photos"] [data-testid="result-photos-share"]')->attr('href'));
        self::assertSame('/en/share-my-photos', $this->page($browser, '/en/player-profile/' . self::JOHN . '/photos')->filter('[data-testid="result-photos-share"]')->attr('href'));
        self::assertSame('/en/my-galleries', $own->filter('[data-testid="menu-my-galleries"]')->attr('href'));

        self::assertCount(0, $this->page($browser, '/en/player-profile/' . self::MICHAEL)->filter('[data-testid="result-photos-share"]'), 'Somebody else\'s row');
        self::assertCount(0, $this->page($browser, '/en/player-profile/' . self::MICHAEL . '/photos')->filter('[data-testid="result-photos-share"]'));

        $browser->getCookieJar()->clear();
        self::assertCount(0, $this->page($browser, '/en/player-profile/' . self::JOHN)->filter('[data-testid="result-photos-share"]'), 'A guest');

        // The owner pages are for signed-in players
        $browser->request('GET', '/en/share-my-photos');
        self::assertResponseRedirects();
        $browser->request('GET', '/en/my-galleries');
        self::assertResponseRedirects();
    }

    public function testNothingToShareSaysSo(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::MICHAEL);
        $this->connection()->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = NULL WHERE player_id = :id', ['id' => self::MICHAEL]);

        $page = $this->page($browser, '/en/share-my-photos');
        self::assertNotNull($page->filter('[data-testid="photo-wall-share"]')->attr('disabled'));
        self::assertCount(1, $page->filter('[data-testid="photo-wall-none-shown"]'));
        self::assertCount(1, $page->filter('[data-testid="photo-wall-preview-empty"]'));
    }

    public function testFreeForEveryoneListsPhotoSharing(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, self::JOHN);
        $crawler = $this->page($browser, '/en/membership');
        self::assertStringContainsString('Share your photos by link', $crawler->text());
    }

    private static function assertLinkHeaders(KernelBrowser $browser): void
    {
        $headers = $browser->getResponse()->headers;
        self::assertSame('noindex, nofollow', $headers->get('X-Robots-Tag'));
        self::assertSame('strict-origin', $headers->get('Referrer-Policy'));
        self::assertNoStore($browser);
    }

    /**
     * The token sits only in the gallery's own addresses (the page in every language, `/g/` = the share value, the card
     * in og:image),
     * never inside another route's address - a feedback `?url=` or a `?return=` would carry it to a page loading GA
     */
    private static function assertTokenOnlyInGalleryUrls(string $html, string $token): void
    {
        preg_match_all('~[^\\s"\'<>]*' . preg_quote($token, '~') . '[^\\s"\'<>]*~', $html, $matches);
        self::assertNotEmpty($matches[0]);

        foreach ($matches[0] as $url) {
            self::assertMatchesRegularExpression(
                '~^(http://localhost)?(/g/|(/[a-z]{2})?/(galerie|gallery|galeria|%E3%82%AE%E3%83%A3%E3%83%A9%E3%83%AA%E3%83%BC|ギャラリー)/)' . $token . '(/card-[0-9a-f]{16}\.jpg|\?page=\d+)?$~',
                html_entity_decode($url),
            );
        }
    }

    private static function assertNoStore(KernelBrowser $browser): void
    {
        $cacheControl = (string) $browser->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
    }

    /**
     * The gallery page by its token, as the current viewer (`/g/` redirects there)
     */
    private function open(KernelBrowser $browser, string $token): Crawler
    {
        $crawler = $browser->request('GET', '/en/gallery/' . $token);
        self::assertResponseIsSuccessful('/en/gallery/' . $token);

        return $crawler;
    }

    /**
     * @return string the 404 page's main text (the same page whatever the reason)
     */
    private function gone(KernelBrowser $browser, string $url): string
    {
        $crawler = $browser->request('GET', $url);
        self::assertResponseStatusCodeSame(404, $url);
        self::assertLinkHeaders($browser);
        self::assertSaysOneThing(
            $crawler,
            'gallery-link-gone',
            "This link doesn't work",
            '/',
            $crawler->filter('[data-testid="gallery-link-gone-sign-in"]')->count() > 0 ? '/login?return=/en/my-galleries' : null,
        );

        return trim($crawler->filter('main')->count() > 0 ? $crawler->filter('main')->text() : $crawler->filter('body')->text());
    }

    private function goneForAGuest(KernelBrowser $browser, string $url, string $signBackIn): void
    {
        // The owner opens their own gallery whatever its state (GalleryAccess): ask as a guest
        $browser->getCookieJar()->clear();
        $this->gone($browser, $url);
        TestingLogin::asPlayer($browser, $signBackIn);
    }

    private function page(KernelBrowser $browser, string $url): Crawler
    {
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return $crawler;
    }

    /**
     * Submits the form of the button with this testid and follows the 303 back to the page
     */
    private function submit(KernelBrowser $browser, Crawler $page, string $testid): Crawler
    {
        $button = $page->filter('[data-testid="' . $testid . '"]');
        self::assertCount(1, $button, $testid);
        $browser->submit($button->form());
        self::assertResponseStatusCodeSame(303, $testid);

        return $browser->followRedirect();
    }

    private function token(string $playerId): string
    {
        $token = $this->tokenOrNull($playerId);
        self::assertNotNull($token);

        return $token;
    }

    private function tokenOrNull(string $playerId): null|string
    {
        $token = $this->connection()->fetchOne("SELECT share_token FROM gallery WHERE owner_id = :id AND source = 'photo_wall'", ['id' => $playerId]);

        return is_string($token) ? $token : null;
    }

    private function seed(): void
    {
        // Production-shaped paths: `players/<the player who added it>/…` (AddPuzzleSolvingTimeHandler)
        $this->photos(PuzzleSolvingTimeFixture::TIME_08, 'john', 3, self::JOHN);
        $this->photos(PuzzleSolvingTimeFixture::TIME_37, 'jane', 1, self::JANE);
    }

    private function photos(string $timeId, string $prefix, int $count, string $folder): void
    {
        $connection = $this->connection();
        $names = ['cover', 'second', 'third'];
        $connection->executeStatement('UPDATE puzzle_solving_time SET finished_puzzle_photo = :path WHERE id = :id', ['path' => 'players/' . $folder . '/' . $prefix . '-cover.jpg', 'id' => $timeId]);

        for ($position = 2; $position <= $count; $position++) {
            $connection->executeStatement(
                'INSERT INTO result_photo (id, puzzle_solving_time_id, path, position, upload_metadata, created_at) VALUES (gen_random_uuid(), :id, :path, :position, NULL, ' . TestClock::SQL_NOW . ')',
                ['id' => $timeId, 'path' => 'players/' . $folder . '/' . $prefix . '-' . $names[$position - 1] . '.jpg', 'position' => $position],
            );
        }

        $connection->executeStatement(
            'INSERT INTO result_media (puzzle_solving_time_id, photos_public, updated_at) VALUES (:id, true, ' . TestClock::SQL_NOW . ') ON CONFLICT (puzzle_solving_time_id) DO UPDATE SET photos_public = true',
            ['id' => $timeId],
        );
    }

    /**
     * @return list<string> the tiles' photos in order: `john-second` for players/<john>/john-second.jpg
     */
    private static function tiles(Crawler $crawler): array
    {
        return $crawler->filter('.rp-tile img')->each(static function (Crawler $img): string {
            self::assertSame(1, preg_match('~/players/[0-9a-f-]+/([a-z0-9-]+)\.jpg$~', (string) $img->attr('src'), $match));

            return $match[1];
        });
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
