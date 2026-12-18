<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Message\WithdrawOnlineMediaConsent;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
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

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        self::forgetCachedAccess($this->browser);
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
