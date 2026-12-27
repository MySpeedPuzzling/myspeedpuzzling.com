<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Share on the pages people send to each other (docs/features/sharing.md): the puzzle page, event / edition / series /
 * organization pages and a player's public lists - one share-link button each, carrying the page's clean address (never
 * ?return=), the platform's own share icon, and nothing where there is nothing to send (a secret puzzle, a draft).
 */
final class SharingButtonsTest extends WebTestCase
{
    private const string WEB = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';
    private const string IOS_APP = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; build/1400; Hotwire Native iOS; Turbo Native iOS; bridge-components: [button share top-bar]';
    private const string ANDROID_APP = 'Mozilla/5.0 (Linux; Android 16; wv) AppleWebKit/537.36 Chrome/143.0.0.0 Mobile Safari/537.36 MySpeedPuzzling Android/1.0.0; build/1400; Hotwire Native Android; Turbo Native Android; bridge-components: [button share top-bar]';

    private const string PUZZLE_URL = 'http://localhost/en/puzzle/' . PuzzleFixture::PUZZLE_500_01;

    #[DataProvider('providePlatforms')]
    public function testThePuzzlePageSharesItsCleanAddress(string $userAgent, string $icon): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01 . '?return=%2Fen%2Fpuzzle&return_title=Puzzles');

        self::assertResponseIsSuccessful();

        // Share in the corner of the head (an icon with its name), and in ⋯ - in the header and in the compact bar that
        // replaces it on scroll
        $head = $crawler->filter('.puzzle-head > .puzzle-head-share');
        self::assertCount(1, $head);
        $this->assertSharesLink($head, self::PUZZLE_URL, $icon);
        self::assertStringContainsString('Piece Puzzle', (string) $head->attr('data-share-link-title-value'));
        self::assertSame('Share', trim($head->filter('[data-share-link-target="label"]')->text()));

        $items = $crawler->filter('[data-testid="puzzle-share-menu-item"] [data-controller="share-link"]');
        self::assertCount(2, $items);
        foreach ($items as $item) {
            $this->assertSharesLink(new Crawler($item, 'http://localhost/'), self::PUZZLE_URL, $icon);
        }
    }

    public function testASecretPuzzleOffersNoShare(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET hide_until = '2999-01-01 00:00:00' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_500_01],
        );
        // Admins see a secret puzzle's page (SecretPuzzleAccess) - nobody else has it to send to
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.puzzle-head-share'));
        self::assertCount(0, $crawler->filter('[data-testid="puzzle-share-menu-item"]'));
        self::assertCount(2, $crawler->filter('.more-menu'), 'the ⋯ menus themselves stay');
    }

    #[DataProvider('providePublicEventPages')]
    public function testAPublicEventPageSharesItsAddress(string $path, string $userAgent, string $icon): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);

        $crawler = $browser->request('GET', $path . '?return=%2Fen%2Fevents&return_title=Events');

        self::assertResponseIsSuccessful();
        $share = $crawler->filter('.ev-detail-actions .ev-action-share');
        self::assertCount(1, $share, $path);
        $this->assertSharesLink($share, 'http://localhost' . $path, $icon);
        self::assertNotSame('', (string) $share->attr('data-share-link-title-value'));
        // Share and the organisers' ⋯ after it are one piece of the row, except on an organization's page
        self::assertCount(str_contains($path, '/organizations/') ? 0 : 1, $crawler->filter('.ev-detail-actions > .ev-actions-end:last-child .ev-action-share'), $path);
    }

    #[DataProvider('provideDraftEventPages')]
    public function testADraftPageOffersNoShare(string $path): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => self::ANDROID_APP]);
        // Their creators see the drafts
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-draft-banner]'), $path);
        self::assertCount(0, $crawler->filter('.ev-action-share'), $path);
        self::assertCount(1, $crawler->filter('.ev-detail-actions .ev-manage'), 'the ⋯ stands there without Share');
    }

    #[DataProvider('providePlatforms')]
    public function testAPublicListHandsItsLinkToTheShareSheet(string $userAgent, string $icon): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);

        self::assertResponseIsSuccessful();
        $share = $crawler->filter('.page-head button[data-share-link-url-value="http://localhost/en/collection/' . CollectionFixture::COLLECTION_PUBLIC . '"]');
        self::assertCount(1, $share);
        $this->assertSharesLink($share, 'http://localhost/en/collection/' . CollectionFixture::COLLECTION_PUBLIC, $icon);
        self::assertStringStartsWith('My Ravensburger Collection – ', (string) $share->attr('data-share-link-title-value'));
        // The old dropdown with the address in a text field is gone
        self::assertCount(0, $crawler->filter('input[readonly][value="http://localhost/en/collection/' . CollectionFixture::COLLECTION_PUBLIC . '"]'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providePlatforms(): iterable
    {
        yield 'web' => [self::WEB, 'bi-box-arrow-up'];
        yield 'iOS app' => [self::IOS_APP, 'bi-box-arrow-up'];
        yield 'Android app' => [self::ANDROID_APP, 'bi-share'];
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function providePublicEventPages(): iterable
    {
        // The icon per platform is the shared button's (the puzzle page checks all three) - one platform per page here
        yield 'event, web' => ['/en/events/' . OrganizationFixture::COMPETITION_RIVERBEND_OPEN_SLUG, self::WEB, 'bi-box-arrow-up'];
        yield 'edition, iOS app' => ['/en/series/' . OrganizationFixture::SERIES_LANTERN_NIGHTS_SLUG . '/lantern-night-one', self::IOS_APP, 'bi-box-arrow-up'];
        yield 'series, Android app' => ['/en/series/' . OrganizationFixture::SERIES_LANTERN_NIGHTS_SLUG, self::ANDROID_APP, 'bi-share'];
        yield 'organization, Android app' => ['/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG, self::ANDROID_APP, 'bi-share'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideDraftEventPages(): iterable
    {
        yield 'draft event' => ['/en/events/' . OrganizationFixture::COMPETITION_DRAFT_NIGHT_SLUG];
        yield 'draft series' => ['/en/series/' . OrganizationFixture::SERIES_QUIET_PINES_DRAFT_SLUG];
        yield 'draft organization' => ['/en/organizations/' . OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT_SLUG];
    }

    private function assertSharesLink(Crawler $button, string $url, string $icon): void
    {
        self::assertSame('share-link', $button->attr('data-controller'));
        self::assertSame('share-link#share', $button->attr('data-action'));
        self::assertSame($url, $button->attr('data-share-link-url-value'));
        self::assertStringNotContainsString('return', $url);
        self::assertStringContainsString($icon, (string) $button->filter('[data-share-link-target="icon"]')->attr('class'));
    }
}
