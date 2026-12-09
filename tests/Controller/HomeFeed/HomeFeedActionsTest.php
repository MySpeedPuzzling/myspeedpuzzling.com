<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\HomeFeed;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\HomeFeedSeeding;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Home's feed with the flag on (docs/features/home-feed/phase-2-feed.md): the first page per chip and platform, the
 * next page, Customize feed's autosave (204 / 422), "Show fewer like this" moving one visible setting, "Hide %name%",
 * the beat card's dismiss and stop, the seen beacon (forward only) - and the statement budget of Home.
 */
final class HomeFeedActionsTest extends WebTestCase
{
    use HomeFeedSeeding;
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    private const string VIEWER = PlayerFixture::PLAYER_REGULAR;
    private const string IOS = 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Hotwire Native iOS; MySpeedPuzzling iOS/1.0.0; build/1300; bridge-components: [button tab-links share haptic search overlay link-menu]';

    protected function setUp(): void
    {
        parent::setUp();
        $this->overrideFeatureFlagEnv('HOME_FEED', true);
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testEveryChipRendersForGuestsPlayersAndTheApps(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);

        foreach (['all', 'following', 'photos', 'records', 'market', 'events'] as $chip) {
            $crawler = $browser->request('GET', '/en/hub?chip=' . $chip);
            self::assertResponseIsSuccessful($chip);
            self::assertCount(1, $crawler->filter('#home-feed [role="feed"]'), $chip);
            self::assertSame('true', $crawler->filter('.hf-chips-bar .hf-chip[data-chip="' . $chip . '"]')->attr('aria-selected'), $chip);
        }

        // A guest's Following: the sign-in card in the list, no ⚙
        $crawler = $browser->request('GET', '/en/hub?chip=following');
        self::assertCount(1, $crawler->filter('#feed-following-empty'));
        self::assertCount(0, $crawler->filter('.hf-customize'));

        TestingLogin::asPlayer($browser, self::VIEWER);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertGreaterThan(0, $crawler->filter('#home-feed article.hf-card')->count());
        self::assertCount(1, $crawler->filter('.hf-customize'));

        $browser->setServerParameter('HTTP_USER_AGENT', self::IOS);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#home-feed[data-live-ignore]'), 'The apps\' held block');
        self::assertCount(0, $crawler->filter('.hf-rail-left'), 'No rails in the apps');
    }

    public function testTheNextPagesComeAsFragments(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($browser, self::VIEWER);

        $crawler = $browser->request('GET', '/en/hub');
        $next = $crawler->filter('.hf-next');

        // Follow the cursors: the 24 h pages, the caught-up marker, then earlier days and the end
        $seen = 0;
        $url = $next->count() > 0 ? $next->attr('data-url') : null;

        while ($url !== null && $seen < 20) {
            $page = $browser->request('GET', (string) $url);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
            $nextPage = $page->filter('.hf-next');
            $url = $nextPage->count() > 0 ? $nextPage->attr('data-url') : null;
            $seen++;
        }

        self::assertLessThan(20, $seen, 'The cursors never end.');

        // A cursor that does not decode is the first page, never an error
        $browser->request('GET', '/en/hub/feed?cursor=garbage');
        self::assertResponseIsSuccessful();
    }

    public function testCustomizeFeedSavesEachSwitch(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::VIEWER);

        $this->post($browser, '/en/hub/feed/settings/change', ['setting' => 'kind:records', 'value' => 'off', 'script' => '1']);
        self::assertResponseStatusCodeSame(204);
        $this->post($browser, '/en/hub/feed/settings/change', ['setting' => 'kind:nonsense', 'value' => 'off', 'script' => '1']);
        self::assertResponseStatusCodeSame(422);
        $this->post($browser, '/en/hub/feed/settings/change', ['setting' => 'pieces', 'value' => ['under_500', '1500_plus'], 'script' => '1']);
        self::assertResponseStatusCodeSame(204);

        $row = $this->settings();
        self::assertSame(['records' => false], json_decode($row['kinds'], true));
        self::assertSame(['1500_plus', 'under_500'], json_decode($row['piece_buckets'], true));
        self::assertSame(2, (int) $row['settings_version']);

        $crawler = $browser->request('GET', '/en/hub/feed/settings');
        self::assertResponseIsSuccessful();
        self::assertNull($crawler->filter('input[data-setting="kind:records"]')->attr('checked'));

        $this->post($browser, '/en/hub/feed/settings/reset', []);
        self::assertResponseRedirects();
        self::assertSame('[]', $this->settings()['kinds']);

        // Done: the apps close the sheet and reload Home under it
        $browser->setServerParameter('HTTP_USER_AGENT', self::IOS);
        $this->post($browser, '/en/hub/feed/settings/done', []);
        self::assertResponseRedirects('/refresh_historical_location', 303);
    }

    public function testShowFewerMovesFinishesFromOneStepAndUndoBringsItBack(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::VIEWER);

        $browser->request('POST', '/en/hub/feed/fewer', ['_token' => 'csrf-token', 'step' => 'finishes_from', 'card' => 'feed-card-x'], server: ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html', 'HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseIsSuccessful();
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('action="remove" target="feed-card-x"', $stream);
        self::assertStringContainsString('name="value" value="everyone"', $stream, 'The toast\'s Undo goes back to Everyone');

        // The regular player has a country: Everyone → My country
        self::assertSame('country', $this->settings()['finishes_from']);

        // Without a script: a 303 back to Home, never a 200
        $browser->request('POST', '/en/hub/feed/fewer', ['_token' => 'csrf-token', 'step' => 'records'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertResponseRedirects(expectedCode: 303);
        self::assertSame(['records' => false], json_decode($this->settings()['kinds'], true));
    }

    public function testHidePlayerByTheCardAndShowAgain(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE]);
        TestingLogin::asPlayer($browser, self::VIEWER);

        $eventId = self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT id FROM feed_event WHERE actor_id = :actor AND kind = 'finish' LIMIT 1",
            ['actor' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        self::assertIsString($eventId);

        $this->post($browser, '/en/hub/feed/hide', ['event' => $eventId, 'card' => 'feed-card-' . $eventId, 'name' => 'Sarah']);
        self::assertSame([PlayerFixture::PLAYER_WITH_STRIPE], json_decode($this->settings()['hidden_player_ids'], true));

        $browser->request('GET', '/en/hub/feed?chip=all');
        self::assertStringNotContainsString('Sarah Williams', (string) $browser->getResponse()->getContent(), 'A hidden player still in the feed');

        $this->post($browser, '/en/hub/feed/show', ['position' => '0', 'back' => 'settings']);
        self::assertSame([], json_decode($this->settings()['hidden_player_ids'], true));
    }

    public function testSeenMovesForwardOnly(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::VIEWER);
        $later = rtrim(strtr(base64_encode('2026-10-14 11:00:00.000000|018d0000-0000-0000-0000-0000000000aa'), '+/', '-_'), '=');
        $earlier = rtrim(strtr(base64_encode('2026-10-14 09:00:00.000000|018d0000-0000-0000-0000-0000000000aa'), '+/', '-_'), '=');

        $this->post($browser, '/en/hub/feed/seen', ['top' => $later]);
        self::assertResponseStatusCodeSame(204);
        $this->post($browser, '/en/hub/feed/seen', ['top' => $earlier]);

        self::assertSame('2026-10-14 11:00:00', $this->settings()['seen_until_at']);
    }

    public function testHomeStatementBudget(): void
    {
        $browser = self::createClient();
        self::seedHomeFeed(self::getContainer(), [PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN]);

        // Guest: the rows (+ the rail's cached numbers on the first request only)
        $browser->request('GET', '/en/hub');
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        $this->assertQueryCountAtMost($browser, 2, 'Home with the feed, guest');

        TestingLogin::asPlayer($browser, self::VIEWER);
        $browser->request('GET', '/en/hub');
        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        // today's signed-in Home + settings, rows, beat your time, since
        $this->assertQueryCountAtMost($browser, 14, 'Home with the feed, signed in');

        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub/feed?chip=market');
        $this->assertQueryCountAtMost($browser, 4, 'a next page');

        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/hub/feed/new-count?after=' . rtrim(strtr(base64_encode('2026-10-14 11:00:00.000000|018d0000-0000-0000-0000-0000000000aa'), '+/', '-_'), '='));
        // the profile, the session's remember-me check, settings, one count
        $this->assertQueryCountAtMost($browser, 4, 'the "↑ N new" poll');
    }

    /**
     * @param array<string, string|list<string>> $body
     */
    private function post(KernelBrowser $browser, string $url, array $body): void
    {
        $browser->request('POST', $url, ['_token' => 'csrf-token', ...$body], server: ['HTTP_ORIGIN' => 'http://localhost']);
    }

    /**
     * @return array<string, string>
     */
    private function settings(): array
    {
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT * FROM feed_settings WHERE player_id = :player',
            ['player' => self::VIEWER],
        );
        self::assertIsArray($row);

        return array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $row);
    }
}
