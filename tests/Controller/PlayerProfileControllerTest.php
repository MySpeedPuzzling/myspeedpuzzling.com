<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\NothingElseOnOwnProfile;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PlayerProfileControllerTest extends WebTestCase
{
    use NothingElseOnOwnProfile;

    public function testAnonymousUserCanAccessPage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);

        $this->assertResponseIsSuccessful();
    }

    public function testProfileFeedOnlyCountsItsLabelsUpWithoutRefreshing(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);

        self::assertCount(0, $crawler->filter('[data-controller~="live-refresh"]'));
        self::assertCount(0, $crawler->filter('[data-poll]'));
        self::assertCount(1, $crawler->filter('[data-controller~="relative-time"]'));
        self::assertGreaterThan(0, $crawler->filter('[data-controller~="relative-time"] tr[id^="activity-player-"] time[data-relative-time]')->count());
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);

        $this->assertResponseIsSuccessful();
    }

    public function testEveryLabelBelongsToOneFieldOnly(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_WITH_STRIPE);

        $this->assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('input[data-model$="onlyFirstTries"]'), 'The average time chart and the solved puzzles both have the switch');

        // A label acts on the first element with its id: a shared id would flip the switch of another component
        foreach ($crawler->filter('label[for]')->extract(['for']) as $target) {
            self::assertIsString($target);
            self::assertCount(1, $crawler->filter(sprintf('[id="%s"]', $target)), sprintf('The label for "%s" must have exactly one field', $target));
        }
    }

    public function testNewcomerSeesGettingStartedOnTheirOwnProfileOnly(): void
    {
        $browser = self::createClient();
        $this->nothingToCheck($browser);
        $this->puzzledClosed($browser, PlayerFixture::PLAYER_REGULAR);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);
        self::assertCount(1, $crawler->filter('.getting-started'));
        self::assertCount(5, $crawler->filter('.getting-started-step'));

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertCount(0, $crawler->filter('.getting-started'));
    }

    public function testAnonymousVisitorSeesNoGettingStartedCard(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR);

        self::assertCount(0, $crawler->filter('.getting-started'));
    }

    public function testUnknownPlayerReturns404(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/player-profile/' . Uuid::uuid7()->toString());

        $this->assertResponseStatusCodeSame(404);
    }
}
