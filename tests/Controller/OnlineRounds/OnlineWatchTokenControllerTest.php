<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\OnlineStage\StageWatchScene;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The spectators' keys: the round studio's old `POST /en/online-rounds/{roundId}/watch/token` (`online_watch_token`) is
 * retired - `watch_moved` 404, so an old page still open stops asking (watch_view.js: 404 = gone) - and "Watch the stage"
 * keeps its number of spectators (ONLINE_WATCH_MAX_SPECTATORS) and its limit per client address (`online_watch_ip`).
 * The stage key itself: OnlineStageWatchControllerTest; the count's window and lock: StudioSpectatorsTest.
 */
final class OnlineWatchTokenControllerTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string URL = '/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/watch/token';
    private const string HOST = PlayerFixture::PLAYER_ADMIN;

    private null|false|string $originalMaxSpectators = null;

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        if ($this->originalMaxSpectators !== null) {
            if ($this->originalMaxSpectators === false) {
                unset($_ENV['ONLINE_WATCH_MAX_SPECTATORS'], $_SERVER['ONLINE_WATCH_MAX_SPECTATORS']);
            } else {
                $_ENV['ONLINE_WATCH_MAX_SPECTATORS'] = $this->originalMaxSpectators;
                $_SERVER['ONLINE_WATCH_MAX_SPECTATORS'] = $this->originalMaxSpectators;
            }
        }

        parent::tearDown();
    }

    public function testTheStudiosKeyIsGone(): void
    {
        $browser = self::createClient();
        StageWatchScene::open($browser->getContainer(), self::HOST);
        RealtimeKitHttpMock::reset();

        $browser->request('POST', self::URL, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertRefused($browser, 404, 'watch_moved');
        self::assertSame([], $browser->getResponse()->headers->getCookies());
        self::assertSame([], RealtimeKitHttpMock::requests(), 'nothing asked of RealtimeKit');

        $browser->request('GET', self::URL);
        self::assertResponseStatusCodeSame(405);
    }

    public function testTheNumberOfSpectatorsIsConfigured(): void
    {
        $this->limitSpectatorsTo('2');
        $browser = self::createClient();
        StageWatchScene::open($browser->getContainer(), self::HOST);
        StageWatchScene::openTheMeeting($browser->getContainer()->get(Connection::class));

        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer(['live_participants' => 2]));
        $browser->request('POST', StageWatchScene::TOKEN);
        self::assertRefused($browser, 409, 'stage_full');

        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer(['live_participants' => 1]));
        $browser->request('POST', StageWatchScene::TOKEN);
        self::assertResponseIsSuccessful();
    }

    public function testOneAddressAskingTooOftenIsToldWhenToComeBack(): void
    {
        $browser = self::createClient();
        StageWatchScene::open($browser->getContainer(), self::HOST);
        RealtimeKitHttpMock::reset();
        $ip = '198.51.100.' . random_int(1, 254);
        /** @var RateLimiterFactoryInterface $limiter */
        $limiter = $browser->getContainer()->get('online_rate_limiter.online_watch_ip');

        try {
            $limiter->create($ip)->consume($limiter->create($ip)->consume(0)->getLimit());

            foreach ([StageWatchScene::TOKEN, self::URL] as $url) {
                $browser->request('POST', $url, server: ['REMOTE_ADDR' => $ip]);
                self::assertRefused($browser, 429, 'rate_limited');
                $retryAfter = $browser->getResponse()->headers->get('Retry-After');
                self::assertIsString($retryAfter);
                self::assertGreaterThanOrEqual(1, (int) $retryAfter);
                // The limiter rounds the moment of the next free request up to a whole second
                self::assertLessThanOrEqual(61, (int) $retryAfter);
            }

            // Refused before anything was read - RealtimeKit included
            self::assertSame([], RealtimeKitHttpMock::requests());

            // Another address is not held up
            $browser->request('POST', StageWatchScene::TOKEN, server: ['REMOTE_ADDR' => '203.0.113.' . random_int(1, 254)]);
            self::assertResponseIsSuccessful();
        } finally {
            $limiter->create($ip)->reset();
        }
    }

    private function limitSpectatorsTo(string $limit): void
    {
        if ($this->originalMaxSpectators === null) {
            $original = $_ENV['ONLINE_WATCH_MAX_SPECTATORS'] ?? false;
            $this->originalMaxSpectators = is_string($original) ? $original : false;
        }

        $_ENV['ONLINE_WATCH_MAX_SPECTATORS'] = $limit;
        $_SERVER['ONLINE_WATCH_MAX_SPECTATORS'] = $limit;
    }

    private static function assertRefused(KernelBrowser $browser, int $status, string $error): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertSame(['error' => $error], json_decode((string) $browser->getResponse()->getContent(), true));
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }
}
