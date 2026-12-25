<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\NothingElseOnOwnProfile;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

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

    public function testPersonalInfoShowsWhatIsFilledIn(): void
    {
        $browser = self::createClient();
        $profile = '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR;
        $this->fillIn(['bio' => "Cats & <b>landscapes</b>\n\nTea too", 'city' => 'Prague', 'facebook' => '  ', 'instagram' => null, 'twitch' => null]);

        // A visitor: the filled fields only, the words as they were typed
        $info = $browser->request('GET', $profile)->filter('#info');
        self::assertSame(['About me', 'Location', 'Nationality'], $info->filter('dt')->each(static fn (Crawler $name): string => $name->text()));
        self::assertStringContainsString('Cats &amp; &lt;b&gt;landscapes&lt;/b&gt;<br>', $info->filter('dd')->first()->html());
        self::assertCount(0, $info->filter('[data-testid="profile-info-add"]'));

        // Nothing filled in: no switch with one choice, the activity stands under its name
        $this->fillIn(['bio' => ' ', 'city' => null, 'country' => null]);
        $page = $browser->request('GET', $profile);
        self::assertCount(0, $page->filter('#info, #info-tab, #recent-activity-tab'));
        self::assertCount(1, $page->filter('#recent-activity'));
        self::assertContains('Recent activity', $page->filter('h2.part-title')->each(static fn (Crawler $title): string => $title->text()));

        // The owner always has it, with the one way to fill it in
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $info = $browser->request('GET', $profile)->filter('#info');
        self::assertCount(0, $info->filter('dt'));
        self::assertSame('/en/edit-profile', $info->filter('[data-testid="profile-info-add"]')->attr('href'));

        $this->fillIn(['bio' => 'Cats', 'city' => 'Prague', 'country' => 'cz', 'facebook' => 'sample', 'instagram' => 'sample', 'twitch' => 'sample']);
        $info = $browser->request('GET', $profile)->filter('#info');
        self::assertCount(6, $info->filter('dt'));
        self::assertCount(0, $info->filter('[data-testid="profile-info-add"]'));
    }

    /**
     * @param array<string, null|string> $fields
     */
    private function fillIn(array $fields): void
    {
        self::getContainer()->get(Connection::class)->update('player', $fields, ['id' => PlayerFixture::PLAYER_REGULAR]);
    }
}
