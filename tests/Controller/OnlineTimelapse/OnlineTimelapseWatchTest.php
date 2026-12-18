<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineTimelapse;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\PruneOnlineMedia;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Watching a time-lapse video (docs/features/online-competitions/venue.md §5 "Watching"): the owner (the proven link's
 * player) watches, downloads and decides; anybody else watches only while the owner allows it, the round's results are
 * published and the event is public - never a download; the video is gone after its 30 days. The blocklist, private
 * profiles and drafts: the canaries (OnlineTimelapseScene in Blocklist / PrivateProfile / Draft canary tests).
 */
final class OnlineTimelapseWatchTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string OWNER = PlayerFixture::PLAYER_REGULAR;
    private const string OTHER = PlayerFixture::PLAYER_ADMIN;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        $this->browser = self::createClient(server: ['HTTPS' => 'on']);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    public function testTheOwnerWatchesDownloadsAndDecidesWhetherOthersMayWatch(): void
    {
        $videoId = OnlineTimelapseScene::seed($this->browser->getContainer(), shared: false);
        TestingLogin::asPlayer($this->browser, self::OWNER);

        $crawler = $this->browser->request('GET', OnlineTimelapseScene::watchPage($videoId));
        self::assertResponseIsSuccessful();
        $this->assertPrivateNoStore();
        self::assertStringContainsString('noindex', (string) $this->browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertStringContainsString('X-Fake-Signature=get', (string) $crawler->filter('[data-testid="online-timelapse-player"]')->attr('src'));
        self::assertCount(1, $crawler->filter('[data-testid="online-timelapse-download"]'));
        self::assertStringContainsString('Only you can watch this video.', $crawler->filter('[data-testid="online-timelapse-share"]')->text());

        // Download = a fresh link answered as an attachment
        $this->browser->request('GET', OnlineTimelapseScene::watchPage($videoId) . '/download');
        self::assertResponseStatusCodeSame(302);
        self::assertStringContainsString('response-content-disposition=attachment', (string) $this->browser->getResponse()->headers->get('Location'));
        $this->assertPrivateNoStore();

        // "Let others watch it"
        $crawler = $this->browser->request('GET', OnlineTimelapseScene::watchPage($videoId));
        $this->browser->submit($crawler->filter('[data-testid="online-timelapse-share"]')->form());
        self::assertResponseStatusCodeSame(303);
        $crawler = $this->browser->followRedirect();
        self::assertStringContainsString('Others can watch this video.', $crawler->filter('[data-testid="online-timelapse-share"]')->text());
        self::assertNotNull($this->database()->fetchOne('SELECT shared_at FROM online_timelapse_video WHERE id = :id', ['id' => $videoId]));

        // "Your time-lapse is ready" in the bell (OnlineTimelapseRenderTest makes the row) opens the round's video
        $this->database()->executeStatement(
            "INSERT INTO notification (id, type, notified_at, player_id, target_competition_round_id) VALUES (:id, 'OnlineTimelapseReady', " . TestClock::SQL_NOW . ', :player, :round)',
            ['id' => Uuid::uuid7()->toString(), 'player' => self::OWNER, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $bell = $this->browser->request('GET', '/en/notifications');
        $row = $bell->filter('[data-testid="online-timelapse-notification"]');
        self::assertCount(1, $row);
        self::assertStringContainsString('Your time-lapse of Online Round', $row->text());
        self::assertCount(1, $row->filter('a[href="/en/time-lapse/round/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '"]'));

        // The bell's link: the owner's newest video of the round
        $this->browser->request('GET', '/en/time-lapse/round/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertResponseRedirects('/en/time-lapse/' . $videoId);
    }

    public function testOthersWatchOnlyWhatTheOwnerSharesAfterTheResultsAndNeverDownload(): void
    {
        $unshared = OnlineTimelapseScene::seed($this->browser->getContainer(), shared: false);
        TestingLogin::asPlayer($this->browser, self::OTHER);

        $this->browser->request('GET', OnlineTimelapseScene::watchPage($unshared));
        self::assertResponseStatusCodeSame(404);

        $shared = OnlineTimelapseScene::seed($this->browser->getContainer());
        $crawler = $this->browser->request('GET', OnlineTimelapseScene::watchPage($shared));
        self::assertResponseIsSuccessful();
        $this->assertPrivateNoStore();
        self::assertCount(1, $crawler->filter('[data-testid="online-timelapse-player"]'));
        self::assertCount(0, $crawler->filter('[data-testid="online-timelapse-download"]'));
        self::assertCount(0, $crawler->filter('[data-testid="online-timelapse-share"]'));

        // Somebody else never downloads nor decides
        $this->browser->request('GET', OnlineTimelapseScene::watchPage($shared) . '/download');
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('POST', OnlineTimelapseScene::watchPage($shared) . '/share', ['shared' => '0', '_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        $this->browser->request('GET', '/en/time-lapse/round/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertResponseStatusCodeSame(404);

        // A guest watches a shared one too, and finds it on the round's results page
        $guest = $this->guest();
        $guest->request('GET', OnlineTimelapseScene::watchPage($shared));
        self::assertResponseIsSuccessful();
        $results = $guest->request('GET', OnlineTimelapseScene::RESULTS_PAGE);
        self::assertCount(1, $results->filter(sprintf('[data-testid="round-timelapse-videos"] a[href="/en/time-lapse/%s"]', $shared)));
        self::assertCount(0, $results->filter(sprintf('a[href="/en/time-lapse/%s"]', $unshared)));

        // Results not published (again): nobody but the owner
        $this->database()->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $guest->request('GET', OnlineTimelapseScene::watchPage($shared));
        self::assertResponseStatusCodeSame(404);
    }

    public function testAVideoPastItsThirtyDaysIsGoneForEverybody(): void
    {
        $videoId = OnlineTimelapseScene::seed($this->browser->getContainer(), daysAgo: 31);
        $this->browser->getContainer()->get(MessageBusInterface::class)->dispatch(new PruneOnlineMedia(30));

        self::assertFalse($this->database()->fetchOne('SELECT 1 FROM online_timelapse_video WHERE id = :id', ['id' => $videoId]));
        TestingLogin::asPlayer($this->browser, self::OWNER);
        $this->browser->request('GET', OnlineTimelapseScene::watchPage($videoId));
        self::assertResponseStatusCodeSame(404);
        $this->guest()->request('GET', OnlineTimelapseScene::watchPage($videoId));
        self::assertResponseStatusCodeSame(404);
    }

    public function testNothingOfItWhileTheTimelapseIsOff(): void
    {
        $videoId = OnlineTimelapseScene::seed($this->browser->getContainer());
        $this->overrideFeatureFlagEnv('ONLINE_TIMELAPSE', false);
        $browser = $this->guest();

        $browser->request('GET', OnlineTimelapseScene::watchPage($videoId));
        self::assertResponseStatusCodeSame(404);
        $results = $browser->request('GET', OnlineTimelapseScene::RESULTS_PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $results->filter('[data-testid="round-timelapse-videos"]'));
    }

    private function assertPrivateNoStore(): void
    {
        $cacheControl = (string) $this->browser->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('no-store', $cacheControl);
    }

    private function guest(): KernelBrowser
    {
        $this->browser->getCookieJar()->clear();

        return $this->browser;
    }

    private function database(): Connection
    {
        return $this->browser->getContainer()->get(Connection::class);
    }
}
