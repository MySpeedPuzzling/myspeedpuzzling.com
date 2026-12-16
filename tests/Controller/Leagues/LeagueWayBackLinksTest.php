<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * An organiser finds her league, its organization and herself again (docs/features/leagues/README.md "The way to your
 * leagues") - and nobody else sees any of those links.
 */
final class LeagueWayBackLinksTest extends WebTestCase
{
    private const string LEAGUE_PAGE = '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG;
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
    }

    public function testTheOrganiserOfAPublishedLeagueIsOneClickFromEverythingSheManages(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);

        // The public page of her league
        $crawler = $this->browser->request('GET', self::LEAGUE_PAGE);
        self::assertResponseIsSuccessful();
        self::assertSame('/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS, $crawler->filter('[data-league-manage-link]')->attr('href'));
        // A guest right after her: nothing of hers stays in the shared copy
        $this->browser->getCookieJar()->clear();
        $this->browser->request('GET', self::LEAGUE_PAGE);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-league-manage-link]');
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $crawler = $this->browser->request('GET', self::LEAGUE_PAGE);
        // One entry in the account menu, to everything she organizes
        self::assertSame(['/en/you-organize'], $crawler->filter('[data-testid="menu-organize"]')->extract(['href']));

        $crawler = $this->browser->request('GET', '/en/you-organize');
        self::assertSame('/en/my-leagues', $crawler->filter('[data-your-leagues]')->attr('href'));
        $crawler = $this->browser->request('GET', '/en/events');
        self::assertSame('/en/my-leagues', $crawler->filter('[data-events-my-leagues]')->attr('href'));

        // Her profile and her organization lead to each other
        $profile = '/en/player-profile/' . self::ORGANISER;
        $organization = '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG;
        $crawler = $this->browser->request('GET', $profile);
        self::assertResponseIsSuccessful();
        self::assertContains($organization, $crawler->filter('[data-own-organization]')->extract(['href']));
        $crawler = $this->browser->request('GET', $organization);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-org-own-profile]'));

        // Somebody else's profile never names what its player runs, whoever looks
        $this->browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSelectorNotExists('[data-own-organization]');
    }

    public function testNobodyElseSeesTheOrganisersLinks(): void
    {
        // A guest first: the table part is shared from then on
        $this->browser->request('GET', self::LEAGUE_PAGE);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-league-manage-link]');

        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        foreach ([self::LEAGUE_PAGE, '/en/events', '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG, '/en/player-profile/' . self::ORGANISER] as $url) {
            $crawler = $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertCount(0, $crawler->filter('[data-league-manage-link], [data-events-my-leagues], [data-org-own-profile], [data-own-organization], [data-testid="menu-organize"]'), $url);
        }

        // A guest after the organiser: nothing of hers stays in what guests share
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $this->browser->request('GET', self::LEAGUE_PAGE);
        self::assertSelectorExists('[data-league-manage-link]');
        $this->browser->getCookieJar()->clear();
        $this->browser->request('GET', self::LEAGUE_PAGE);
        self::assertSelectorNotExists('[data-league-manage-link]');
    }

    public function testEnterTimesLeadsBackToTheLeague(): void
    {
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
        $manage = '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS;

        foreach ([$manage, $manage . '/weeks'] as $page) {
            $enterTimes = (string) $this->browser->request('GET', $page)->filter('[data-league-enter-times]')->first()->attr('href');
            $crawler = $this->browser->request('GET', $enterTimes);
            self::assertResponseIsSuccessful();
            $back = $crawler->filter('a[data-live-results-target="organiserLink"]');
            self::assertSame($page, $back->attr('href'));
            self::assertNull($back->attr('data-href'), 'the script fills only the event\'s own links');
            self::assertSame('Back to ' . LeagueFixture::LEAGUE_PAIRS_NAME, $back->attr('aria-label'));
        }

        // Opened on its own, or with an address that leaves the site: the event's rounds as always
        $live = explode('?', $enterTimes)[0];

        foreach ([$live, $live . '?return=' . urlencode('https://example.com/')] as $url) {
            $back = $this->browser->request('GET', $url)->filter('a[data-live-results-target="organiserLink"]');
            self::assertSame('#', $back->attr('href'));
            self::assertNotNull($back->attr('data-href'));
        }
    }
}
