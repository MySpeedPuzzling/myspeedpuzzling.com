<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The organisers' preview of an unpublished league's public page (docs/features/leagues/README.md "Visibility"):
 * LEAGUE_EDIT (the home's editors and admins) see the page as the public will, with the preview banner + Publish,
 * noindex and never publicly cached; everybody else keeps the 404. LeagueFixture: Riverbend is unpublished (home = the
 * Riverbend organization, public; created by PLAYER_WITH_STRIPE, maintained by PLAYER_WITH_FAVORITES).
 */
final class LeaguePreviewTest extends WebTestCase
{
    private const string PREVIEW = '/en/leagues/' . LeagueFixture::LEAGUE_RIVERBEND_SLUG;
    private const string PUBLISHED = '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testAGuestAndAnotherPlayerGetTheNotFound(): void
    {
        $this->browser->request('GET', self::PREVIEW);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('GET', self::PREVIEW);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function editors(): iterable
    {
        yield 'the home\'s owner' => [PlayerFixture::PLAYER_WITH_STRIPE];
        yield 'the home\'s editor' => [PlayerFixture::PLAYER_WITH_FAVORITES];
        yield 'an admin' => [PlayerFixture::PLAYER_ADMIN];
    }

    #[DataProvider('editors')]
    public function testWhoeverMayEditTheLeagueSeesThePreview(string $player): void
    {
        TestingLogin::asPlayer($this->browser, $player);
        $crawler = $this->browser->request('GET', self::PREVIEW);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-league-preview-banner]', 'Preview - this league is not published yet. Only you and the other organisers can see it.');
        self::assertSelectorTextContains('[data-league-title]', 'Riverbend');
        self::assertCount(1, $crawler->filter('meta[name="robots"][content="noindex, nofollow"]'));
        self::assertSame('/en/manage-league/' . LeagueFixture::LEAGUE_RIVERBEND, $crawler->filter('[data-league-preview-manage]')->attr('href'));
        // Not live: the fragment and the live signal stay 404 / silent until the league is public
        self::assertCount(0, $crawler->filter('[data-controller~="standing-live"]'));

        $cacheControl = (string) $this->browser->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);
        self::assertStringNotContainsString('s-maxage', $cacheControl);
    }

    public function testPublishFromTheBannerReturnsToThePublicPage(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $this->browser->request('GET', self::PREVIEW);
        $this->browser->submit($crawler->filter('[data-league-preview-publish]')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertSame(self::PREVIEW, $this->browser->getResponse()->headers->get('Location'));
        self::assertTrue(self::getContainer()->get(Connection::class)->fetchOne('SELECT published_at IS NOT NULL FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]));

        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-league-preview-banner]');
    }

    public function testPublishWithAForeignReturnGoesToTheManagePage(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', self::PREVIEW);
        $form = $crawler->filter('[data-league-preview-publish]')->form();
        $form['return'] = 'https://example.com/elsewhere';
        $this->browser->submit($form);

        self::assertResponseStatusCodeSame(303);
        self::assertSame('/en/manage-league/' . LeagueFixture::LEAGUE_RIVERBEND, $this->browser->getResponse()->headers->get('Location'));
    }

    public function testAPublishedLeagueHasNoBannerForItsOrganiserEither(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $this->browser->request('GET', self::PUBLISHED);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-league-preview-banner]');
        self::assertCount(0, $crawler->filter('meta[name="robots"][content^="noindex"]'));
        self::assertCount(1, $crawler->filter('[data-controller~="standing-live"]'));
        self::assertStringNotContainsString('no-store', (string) $this->browser->getResponse()->headers->get('Cache-Control'));
    }

    public function testTheManagePageLinksThePublicPage(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $this->browser->request('GET', '/en/manage-league/' . LeagueFixture::LEAGUE_RIVERBEND);
        self::assertSame(self::PREVIEW, $crawler->filter('[data-league-public-link="preview"]')->attr('href'));
        self::assertSame('Preview the public page', $crawler->filter('[data-league-public-link]')->attr('title'));

        $crawler = $this->browser->request('GET', '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertSame(self::PUBLISHED, $crawler->filter('[data-league-public-link="view"]')->attr('href'));
    }
}
