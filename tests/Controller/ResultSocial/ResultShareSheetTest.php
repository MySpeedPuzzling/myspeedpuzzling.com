<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\ResultSocial;

use SpeedPuzzling\Web\Services\ResultPhotos\ResultCardPhoto;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\ResultShareFormat;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A result's share sheet (docs/features/home-feed/phase-3-reactions-share.md "The share sheet", Jan 2026-12-11): the
 * result's own people get it - the square card always (the owners' `?e=` card), the story card only for the tracker of
 * a public result; everybody else gets a 404 and only "Share link" in ⋯. Every Share entry an owner sees opens a sheet
 * (a Share that does nothing is what a tester hit, 2026-12-11).
 */
final class ResultShareSheetTest extends WebTestCase
{
    // PLAYER_WITH_FAVORITES's solo time - a public tracker
    private const string PUBLIC_TIME = PuzzleSolvingTimeFixture::TIME_18;
    private const string PUBLIC_OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;
    // PLAYER_PRIVATE's own solo time
    private const string PRIVATE_TIME = PuzzleSolvingTimeFixture::TIME_16;
    // PLAYER_REGULAR tracked it, PLAYER_PRIVATE is the other member of the pair
    private const string PAIR_TIME = PuzzleSolvingTimeFixture::TIME_12;

    private const string ANDROID_WITH_IMAGE_ACTIONS = 'MySpeedPuzzling Android/1.0.0; build/1400; Hotwire Native Android; Turbo Native Android; bridge-components: [auth-state button top-bar share haptic image-menu image-actions]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)';
    private const string IOS_WITHOUT_IMAGE_ACTIONS = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; build/1191; Hotwire Native iOS; Turbo Native iOS; bridge-components: [auth-state button top-bar share haptic]';

    public function testTheTrackerOfAPublicResultGetsBothCardsSquareFirst(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PUBLIC_OWNER);

        $crawler = $browser->request('GET', '/en/result/' . self::PUBLIC_TIME . '/share');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        $preview = $crawler->filter('[data-result-share-target="preview"]');
        self::assertStringContainsString('/result-image/' . self::PUBLIC_TIME, (string) $preview->attr('src'));
        self::assertStringContainsString('e=' . $this->editorKey(self::PUBLIC_TIME), (string) $preview->attr('src'));
        self::assertCount(1, $crawler->filter('[data-testid="result-share-formats"]'));
        self::assertNotNull($crawler->filter('[data-testid="result-share-format-square"]')->attr('checked'));
        self::assertNull($crawler->filter('[data-testid="result-share-format-story"]')->attr('checked'));
        self::assertStringContainsString('/story/', (string) $crawler->filter('[data-testid="result-share-format-story"]')->attr('data-url'));
        // The web: Save image is a download, Share waits for the browser to say it shares files
        self::assertSame('a', $crawler->filter('[data-testid="result-share-save"]')->nodeName());
        self::assertNotNull($crawler->filter('[data-testid="result-share-share"]')->attr('hidden'));
        self::assertCount(1, $crawler->filter('[data-testid="result-share-copy-link"]'));
    }

    public function testTheSheetOpensOnTheFormatPickedLast(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PUBLIC_OWNER);
        $browser->getCookieJar()->set(new Cookie(ResultShareFormat::COOKIE, 'story'));

        $crawler = $browser->request('GET', '/en/result/' . self::PUBLIC_TIME . '/share');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('/story/', (string) $crawler->filter('[data-result-share-target="preview"]')->attr('src'));
        self::assertNotNull($crawler->filter('[data-testid="result-share-format-story"]')->attr('checked'));
        self::assertNull($crawler->filter('[data-testid="result-share-format-square"]')->attr('checked'));
        self::assertSame('story', $crawler->filter('[data-testid="result-share"]')->attr('data-result-share-format-value'));

        // A result without a story card opens on Square whatever was picked last
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $crawler = $browser->request('GET', '/en/result/' . self::PRIVATE_TIME . '/share');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('/result-image/', (string) $crawler->filter('[data-result-share-target="preview"]')->attr('src'));
    }

    /**
     * A private owner shares the square card (as from the ☰ menu before) - never a story card: it would carry her name
     * out (phase-3 "Privacy": no story card for a private owner)
     */
    public function testAPrivateOwnerGetsTheSquareCardOnly(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        $crawler = $browser->request('GET', '/en/result/' . self::PRIVATE_TIME . '/share');
        self::assertResponseIsSuccessful();
        $page = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString('/story/', $page);
        self::assertCount(0, $crawler->filter('[data-testid="result-share-formats"]'));
        self::assertStringContainsString('e=' . $this->editorKey(self::PRIVATE_TIME), (string) $crawler->filter('[data-result-share-target="preview"]')->attr('src'));
    }

    public function testAPairMemberWhoDidNotTrackItGetsTheSquareCard(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        $crawler = $browser->request('GET', '/en/result/' . self::PAIR_TIME . '/share');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('/story/', (string) $browser->getResponse()->getContent());
        self::assertStringContainsString('/result-image/' . self::PAIR_TIME, (string) $crawler->filter('[data-result-share-target="preview"]')->attr('src'));
    }

    public function testNobodyElseGetsTheSheetNorTheOwnersCard(): void
    {
        $browser = self::createClient();

        // A guest
        $browser->request('GET', '/en/result/' . self::PUBLIC_TIME . '/share');
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/result/' . self::PUBLIC_TIME . '/share');
        self::assertResponseStatusCodeSame(404);

        // Their ⋯ on the result detail: "Share link" only, and no owners' card key anywhere in the page
        $crawler = $browser->request('GET', '/en/result/' . self::PUBLIC_TIME);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="result-share-open"]'));
        self::assertCount(1, $crawler->filter('.post-more [data-controller="share-link"]'));
        self::assertStringNotContainsString($this->editorKey(self::PUBLIC_TIME), (string) $browser->getResponse()->getContent());
    }

    public function testTheOwnersDetailOffersTheSheetInsteadOfTheLink(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::PUBLIC_OWNER);

        $crawler = $browser->request('GET', '/en/result/' . self::PUBLIC_TIME);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.post-more [data-testid="result-share-open"]'));
        self::assertCount(0, $crawler->filter('.post-more [data-controller="share-link"]'));
        // The detail's ⋯ never mints the owners' card key - only the sheet does
        self::assertStringNotContainsString($this->editorKey(self::PUBLIC_TIME), (string) $browser->getResponse()->getContent());
    }

    /**
     * Every Share entry an owner is shown opens a sheet: the recap's link, the result detail's ⋯, the profile's ☰
     */
    public function testEveryShareEntryAnOwnerSeesOpensASheet(): void
    {
        $browser = self::createClient();
        $opened = 0;

        foreach (
            [
            [self::PUBLIC_OWNER, '/en/time-added/' . self::PUBLIC_TIME],
            [self::PUBLIC_OWNER, '/en/result/' . self::PUBLIC_TIME],
            [self::PUBLIC_OWNER, '/en/player-profile/' . self::PUBLIC_OWNER],
            [PlayerFixture::PLAYER_PRIVATE, '/en/time-added/' . self::PRIVATE_TIME],
            [PlayerFixture::PLAYER_PRIVATE, '/en/time-added/' . self::PAIR_TIME],
            [PlayerFixture::PLAYER_REGULAR, '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR],
            ] as [$player, $page]
        ) {
            TestingLogin::asPlayer($browser, $player);
            $crawler = $browser->request('GET', $page);
            self::assertResponseIsSuccessful($page);

            $links = $crawler->filter('[data-testid="result-share-open"]')->each(static fn (Crawler $link): string => (string) $link->attr('href'));

            foreach (array_unique($links) as $href) {
                $browser->request('GET', $href);
                self::assertResponseIsSuccessful("{$page}: {$href}");
                $opened++;
            }
        }

        // The recaps and the detail have one each at least - no test without them
        self::assertGreaterThanOrEqual(4, $opened);
    }

    /**
     * The apps: a shell with `image-actions` gets Copy image + Save image as buttons (its component), one without it
     * Share + Copy link (Share through the `share` bridge, as before) - both right from the server, no buttons appearing
     */
    public function testTheAppsGetTheButtonsTheirShellCanRun(): void
    {
        $crawler = $this->sheetAs(self::ANDROID_WITH_IMAGE_ACTIONS);
        self::assertNull($crawler->filter('[data-testid="result-share-share"]')->attr('hidden'));
        self::assertNull($crawler->filter('[data-testid="result-share-copy-image"]')->attr('hidden'));
        self::assertSame('button', $crawler->filter('[data-testid="result-share-save"]')->nodeName());
        // A site path: the shells download from the site only
        self::assertStringStartsWith('/result-image/', (string) $crawler->filter('[data-testid="result-share"]')->attr('data-result-share-image-url-value'));

        $crawler = $this->sheetAs(self::IOS_WITHOUT_IMAGE_ACTIONS);
        self::assertNull($crawler->filter('[data-testid="result-share-share"]')->attr('hidden'));
        self::assertNotNull($crawler->filter('[data-testid="result-share-copy-image"]')->attr('hidden'));
        self::assertCount(0, $crawler->filter('[data-testid="result-share-save"]'));
        self::assertCount(1, $crawler->filter('[data-testid="result-share-copy-link"]'));
    }

    public function testTheAppsOpenTheSheetAsAVisitTheirPathConfigurationPresents(): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => self::IOS_WITHOUT_IMAGE_ACTIONS]);
        TestingLogin::asPlayer($browser, self::PUBLIC_OWNER);

        $crawler = $browser->request('GET', '/en/result/' . self::PUBLIC_TIME);
        self::assertResponseIsSuccessful();
        self::assertSame('_top', $crawler->filter('[data-testid="result-share-open"]')->attr('data-turbo-frame'));
    }

    private function sheetAs(string $userAgent): Crawler
    {
        self::ensureKernelShutdown();
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);
        TestingLogin::asPlayer($browser, self::PUBLIC_OWNER);
        $crawler = $browser->request('GET', '/en/result/' . self::PUBLIC_TIME . '/share');
        self::assertResponseIsSuccessful();

        return $crawler;
    }

    private function editorKey(string $timeId): string
    {
        return self::getContainer()->get(ResultCardPhoto::class)->editorKey($timeId);
    }
}
