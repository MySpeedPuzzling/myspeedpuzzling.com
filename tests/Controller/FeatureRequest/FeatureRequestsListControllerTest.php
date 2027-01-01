<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\FeatureRequest;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class FeatureRequestsListControllerTest extends WebTestCase
{
    public function testPageLoadsForAnonymousUser(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/feature-requests');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Feature Requests');
    }

    public function testPageLoadsForAuthenticatedUser(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/feature-requests');

        $this->assertResponseIsSuccessful();
    }

    public function testPageLoadsForMember(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/en/feature-requests');

        $this->assertResponseIsSuccessful();
    }

    /**
     * Turbo sends a vote and the answer is counted in its box: every box of the list has a place of its own for it and can take the focus
     */
    public function testAVoteInTheListStaysOnThePage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/feature-requests');

        $votes = $crawler->filter('form[action$="/vote"]');
        self::assertGreaterThan(0, $votes->count());
        self::assertCount($votes->count(), $votes->filter('form:not([data-turbo]) > input[name="in_place"]'));

        $ids = $crawler->filter('[data-testid="request-votes"][tabindex="-1"]')->each(static fn (Crawler $box): string => (string) $box->attr('id'));
        self::assertCount($crawler->filter('[data-testid="request-votes"]')->count(), array_unique($ids));
        self::assertCount(1, $crawler->filter('#votes-left'));
    }

    public function testHintBannerIsVisibleForNewUsers(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/feature-requests');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.notice.is-tip');
    }
}
