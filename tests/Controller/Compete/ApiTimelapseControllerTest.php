<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Message\WithdrawOnlineMediaConsent;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The time-lapse over the participant API (venue.md §5): `POST /api/compete/{token}/timelapse` ("Make my time-lapse") and
 * a chunk's presign on `…/media` - kind `timelapse_chunk`, a binary object of its run.
 */
final class ApiTimelapseControllerTest extends WebTestCase
{
    use CompeteApiRequests;
    use OverridesFeatureFlagEnv;

    private const string PAGE = '/en/compete/';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        // Offered (ONLINE_TIMELAPSE) - its off side is testNothingOfItWhileItIsNotOffered()
        $this->overrideFeatureFlagEnv('ONLINE_TIMELAPSE', true);
        // The own bucket configured in full - without it the time-lapse counts as off (OnlineTimelapseSettings)
        foreach (['ONLINE_MEDIA_PRIMARY_ENDPOINT' => 'https://0123abcd.eu.r2.cloudflarestorage.com', 'ONLINE_MEDIA_PRIMARY_BUCKET' => 'venue-media', 'ONLINE_MEDIA_PRIMARY_ACCESS_KEY' => 'r2-key', 'ONLINE_MEDIA_PRIMARY_SECRET_KEY' => 'r2-secret'] as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }
        $this->browser = self::createClient();
        self::forgetCachedAccess($this->browser);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    /**
     * ONLINE_TIMELAPSE off (the committed default until part G's videos exist): no panel or texts on the page, the state
     * offers nothing and takes no pictures - even with a consent left on the row -, no switch, every chunk refused
     */
    public function testNothingOfItWhileItIsNotOffered(): void
    {
        $this->overrideFeatureFlagEnv('ONLINE_TIMELAPSE', false);
        $this->browser->getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement(
            'UPDATE competition_participant SET online_timelapse_consent_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED],
        );
        $run = $this->startRound();

        $crawler = $this->browser->request('GET', self::PAGE . OnlineRoundsFixture::TOKEN_CONNECTED);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-compete-panel="timelapse"]'));
        self::assertCount(0, $crawler->filter('[data-compete-panel="timelapse_video"]'));
        self::assertStringNotContainsString('timelapse/video', (string) $this->browser->getResponse()->getContent());
        self::assertStringNotContainsString('Make my time-lapse', (string) $this->browser->getResponse()->getContent());

        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'state'));
        $participant = self::json($this->browser)['participant'] ?? null;
        self::assertIsArray($participant);
        self::assertFalse($participant['timelapseOffered']);
        self::assertFalse($participant['timelapse'], 'no pictures, whatever the row says');

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'timelapse'), ['consent' => true]);
        self::assertRefused($this->browser, 404, 'timelapse_off');

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'media'), self::chunk($run));
        self::assertRefused($this->browser, 409, 'timelapse_off');

        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'timelapse/video'));
        self::assertRefused($this->browser, 404, 'timelapse_off');
    }

    /**
     * ONLINE_TIMELAPSE on: the panel's mount element with its texts, and the state offers it
     */
    public function testThePageAndTheStateOfferItWhileItIsOn(): void
    {
        $crawler = $this->browser->request('GET', self::PAGE . OnlineRoundsFixture::TOKEN_CONNECTED);
        self::assertResponseIsSuccessful();
        $panel = $crawler->filter('[data-compete-panel="timelapse"]');
        self::assertCount(1, $panel);
        self::assertStringContainsString('Make my time-lapse', (string) $panel->attr('data-compete-panel-texts'));

        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'state'));
        $participant = self::json($this->browser)['participant'] ?? null;
        self::assertIsArray($participant);
        self::assertTrue($participant['timelapseOffered']);
        self::assertFalse($participant['timelapse'], 'offered, not switched on');
    }

    public function testTheSwitchAndAChunkOfTheRunningRound(): void
    {
        $run = $this->startRound();

        // Off: a chunk is refused, so the phone's outbox lets it go
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'media'), self::chunk($run));
        self::assertRefused($this->browser, 409, 'timelapse_off');

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'timelapse'), ['consent' => true]);
        self::assertResponseIsSuccessful();
        self::assertPrivateNoStore($this->browser);
        self::assertTrue(self::json($this->browser)['timelapse'] ?? null);

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'media'), self::chunk($run));
        self::assertResponseIsSuccessful();
        $answer = self::json($this->browser);
        self::assertIsString($answer['mediaId']);
        self::assertIsString($answer['url']);
        self::assertStringContainsString('/' . OnlineRoundsFixture::PARTICIPANT_CONNECTED . '/' . $answer['mediaId'] . '.mjpeg?', $answer['url']);
        self::assertSame(['Content-Type' => 'application/octet-stream', 'Content-Length' => '2400000'], $answer['headers']);

        // Another run's chunk (before a Reset), and one without its run
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'media'), self::chunk($run - 600_000));
        self::assertRefused($this->browser, 409, 'timelapse_closed');
        $withoutRun = self::chunk($run);
        unset($withoutRun['runStartedAtMs']);
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'media'), $withoutRun);
        self::assertRefused($this->browser, 422, 'invalid_fields');
        // Bigger than a chunk may be
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'media'), [...self::chunk($run), 'bytes' => 9 * 1024 * 1024]);
        self::assertRefused($this->browser, 422, 'media_too_large');

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'timelapse'), ['consent' => false]);
        self::assertFalse(self::json($this->browser)['timelapse'] ?? null);
    }

    public function testTheSwitchTakesABooleanOnly(): void
    {
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'timelapse'), ['consent' => 'yes']);
        self::assertRefused($this->browser, 422, 'invalid_fields');

        self::postJson($this->browser, self::api('NoSuchLinkAnywhere2222', 'timelapse'), ['consent' => true]);
        self::assertRefused($this->browser, 404, 'unknown_link');
    }

    /**
     * A withdrawn media consent (media-consent-withdrawal.md) keeps the time-lapse off, whatever the switch asks
     */
    public function testAWithdrawnConsentKeepsItOff(): void
    {
        $this->browser->getContainer()->get(MessageBusInterface::class)->dispatch(
            new WithdrawOnlineMediaConsent(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, OnlineRoundsFixture::PARTICIPANT_CONNECTED),
        );

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'timelapse'), ['consent' => true]);

        self::assertResponseIsSuccessful();
        self::assertFalse(self::json($this->browser)['timelapse'] ?? null);
    }

    /**
     * "Your time-lapse is ready" on the person's own page (timelapse_video_panel.js): nothing before the worker made it,
     * then short-lived links - watch and download, both the owner's, a guest's link included - and the share switch,
     * which takes a boolean only and nothing before the video is ready; another person's link never gets it
     */
    public function testTheOwnLinkWatchesDownloadsAndSharesItsVideo(): void
    {
        $video = self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'timelapse/video');

        $this->browser->request('GET', $video);
        self::assertResponseIsSuccessful();
        self::assertPrivateNoStore($this->browser);
        self::assertNoVideo($this->browser);
        self::postJson($this->browser, $video, ['shared' => true]);
        self::assertRefused($this->browser, 409, 'timelapse_video_not_ready');

        $videoId = OnlineTimelapseScene::seed($this->browser->getContainer(), shared: false);
        $this->browser->request('GET', $video);
        $answer = self::json($this->browser)['video'] ?? null;
        self::assertIsArray($answer);
        self::assertSame('ready', $answer['status']);
        self::assertFalse($answer['shared']);
        self::assertIsString($answer['watchUrl']);
        self::assertStringContainsString('/' . $videoId . '-' . OnlineTimelapseScene::CLAIM_TOKEN . '.mp4?X-Fake-Signature=get&X-Fake-Expires=900', $answer['watchUrl']);
        self::assertIsString($answer['downloadUrl']);
        self::assertStringContainsString('response-content-disposition=attachment', $answer['downloadUrl']);
        self::assertSame('/en/time-lapse/' . $videoId, $answer['pageUrl']);
        self::assertSame(4334, $answer['durationMs']);

        self::postJson($this->browser, $video, ['shared' => 'yes']);
        self::assertRefused($this->browser, 422, 'invalid_fields');
        self::postJson($this->browser, $video, ['shared' => true]);
        self::assertResponseIsSuccessful();
        $shared = self::json($this->browser)['video'] ?? null;
        self::assertIsArray($shared);
        self::assertTrue($shared['shared']);

        // Another person's link: not theirs
        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'timelapse/video'));
        self::assertNoVideo($this->browser);
    }

    private static function assertNoVideo(KernelBrowser $browser): void
    {
        self::assertResponseIsSuccessful();
        $answer = self::json($browser);
        self::assertArrayHasKey('video', $answer);
        self::assertNull($answer['video']);
    }

    private function startRound(): int
    {
        $entityManager = $this->browser->getContainer()->get(EntityManagerInterface::class);
        $round = $entityManager->find(CompetitionRound::class, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertNotNull($round);
        $round->resetStopwatch();
        $round->startStopwatch(TestClock::now()->modify('-10 minutes'), onlineTiming: true);
        $entityManager->flush();
        self::forgetCachedAccess($this->browser);
        self::assertNotNull($round->stopwatchStartedAt);

        return $round->stopwatchStartedAt->getTimestamp() * 1000;
    }

    /**
     * @return array<string, mixed>
     */
    private static function chunk(int $run): array
    {
        return [
            'deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED,
            'roundId' => OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            'kind' => 'timelapse_chunk',
            'takenMs' => $run + 60_000,
            'bytes' => 2_400_000,
            'contentType' => 'application/octet-stream',
            'runStartedAtMs' => $run,
        ];
    }
}
