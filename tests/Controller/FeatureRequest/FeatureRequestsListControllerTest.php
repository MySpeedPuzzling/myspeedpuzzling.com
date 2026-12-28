<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\FeatureRequest;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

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
     * A vote changes the list it was given in: Turbo sends it, and the answer takes the place of the page - also of a
     * filtered one, whose address Turbo does not know (in the apps it would be one more screen).
     */
    public function testAVoteInTheListStaysOnThePage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/feature-requests');

        $votes = $crawler->filter('form[action$="/vote"]');
        self::assertGreaterThan(0, $votes->count());
        self::assertCount($votes->count(), $votes->filter('[data-turbo-action="replace"]:not([data-turbo])'));
    }

    public function testHintBannerIsVisibleForNewUsers(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/feature-requests');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('.notice.is-tip');
    }
}
