<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineStage;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Controller\OnlineRounds\OnlineWatchTokenController;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\OnlineStage\OnlineStageScene;
use SpeedPuzzling\Web\Tests\OnlineStage\StageWatchScene;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Watch the stage" (venue-parts.md §3 "As built: S"): the page, its state / people / token, the closed page, the
 * old studio addresses that move to it and the keys of those who publish into the day's public stage meeting.
 */
final class OnlineStageWatchControllerTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string HOST = PlayerFixture::PLAYER_ADMIN;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string NORA_TOKEN = 'NoraStageGuestTokenAb2';

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testAnybodyWatchesTheStageWhileSpectatorsAreAllowed(): void
    {
        $browser = self::createClient();
        StageWatchScene::open($browser->getContainer(), self::HOST);

        $crawler = $browser->request('GET', StageWatchScene::PAGE);
        self::assertResponseIsSuccessful();
        $response = $browser->getResponse();
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        self::assertCount(1, $crawler->filter('[data-controller="online-stage-watch"]'));
        self::assertSame('Watch the stage', trim($crawler->filter('h1')->text()));
        // The way back is the web's own (the apps have their native Back)
        self::assertCount(1, $crawler->filter('.online-watch-home.web-back'));
        self::assertCount(0, $crawler->filter('.online-watch-not-public'));
        // The 16:9 box and the results are in the first answer - nothing moves when the key comes
        self::assertCount(1, $crawler->filter('.stage-watch-box'));
        self::assertCount(1, $crawler->filter('.stage-watch-side [data-online-stage-watch-target="results"]'));
        $urls = json_decode((string) $crawler->filter('[data-controller="online-stage-watch"]')->attr('data-online-stage-watch-urls-value'), true);
        self::assertIsArray($urls);
        self::assertSame(['state', 'token', 'people', 'time'], array_keys($urls));
        // Every value is JSON the browser reads as such - escaped once for the attribute, never twice
        foreach (['urls', 'topics', 'texts'] as $value) {
            json_decode((string) $crawler->filter('[data-controller="online-stage-watch"]')->attr("data-online-stage-watch-{$value}-value"), flags: JSON_THROW_ON_ERROR);
        }
        $texts = json_decode((string) $crawler->filter('[data-controller="online-stage-watch"]')->attr('data-online-stage-watch-texts-value'), true);
        self::assertIsArray($texts);
        self::assertSame('Connecting to the stage…', $texts['connecting'] ?? null);

        // The state: the public stage, the round's clock, the results named, the people
        $browser->request('GET', StageWatchScene::STATE);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        $state = $this->json($browser);
        self::assertSame(['stage', 'live', 'round', 'results', 'people', 'serverNowMs'], array_keys($state));
        self::assertTrue($state['live']);
        self::assertIsArray($state['stage']);
        self::assertSame([], $state['stage']['guests']);
        self::assertSame([], $state['stage']['quiet']);
        self::assertIsArray($state['round']);
        self::assertIsArray($state['round']['clock'] ?? null);
        self::assertSame(self::ROUND, $state['round']['clock']['roundId'] ?? null);
        // Nobody's id of ours: no participant, no player
        foreach ([OnlineRoundsFixture::PARTICIPANT_CONNECTED, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, self::HOST] as $id) {
            self::assertStringNotContainsString($id, $content);
        }

        $browser->request('GET', StageWatchScene::PEOPLE);
        self::assertResponseIsSuccessful();
        self::assertSame(['people', 'hosts'], array_keys($this->json($browser)));

        // Every language has the page
        $browser->request('GET', '/online-souteze/' . StageWatchScene::COMPETITION . '/scena/sledovat');
        self::assertResponseIsSuccessful();
    }

    public function testTheClosedPageSaysWhy(): void
    {
        $browser = self::createClient();
        StageWatchScene::open($browser->getContainer(), self::HOST, allowed: false);

        $crawler = $browser->request('GET', StageWatchScene::PAGE);
        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, $crawler->filter('[data-stage-watch="closed"][data-reason="off"]'));
        self::assertSame("Spectators can't watch this event", trim($crawler->filter('h1')->text()));
        self::assertSame('/en/events/online-test-cup', $crawler->filter('.one-thing-button')->attr('href'));

        foreach ([['GET', StageWatchScene::STATE], ['GET', StageWatchScene::PEOPLE], ['POST', StageWatchScene::TOKEN]] as [$method, $url]) {
            $browser->request($method, $url);
            self::assertResponseStatusCodeSame(404, $url);
            self::assertSame(['error' => 'not_found'], $this->json($browser), $url);
        }
        self::assertSame([], RealtimeKitHttpMock::requests(), 'nothing asked of RealtimeKit for a closed page');
    }

    /**
     * Allowed, but the site has no live video: the page says that instead. A round's own switch closes nothing
     * (testADayWithoutLiveVideoIsWatchedToo())
     */
    public function testWithoutLiveVideoOnTheSiteTheClosedPageSaysThat(): void
    {
        $this->turnLiveVideoOff();
        $browser = self::createClient();
        StageWatchScene::open($browser->getContainer(), self::HOST);

        $crawler = $browser->request('GET', StageWatchScene::PAGE);
        self::assertResponseStatusCodeSame(404);
        self::assertCount(1, $crawler->filter('[data-stage-watch="closed"][data-reason="no_video"]'));
        self::assertSame([], RealtimeKitHttpMock::requests(), 'nothing asked of RealtimeKit for a closed page');
    }

    /**
     * A simple-timer day (venue-parts.md §3 "As built: A4"): no puzzle camera, but its hall has the hosts and the guests'
     * talking cameras - spectators watch the Stage as on a camera day
     */
    public function testASimpleTimerDayIsWatchedToo(): void
    {
        $browser = self::createClient();
        StageWatchScene::open($browser->getContainer(), self::HOST);
        $this->connection($browser)->executeStatement("UPDATE online_round SET camera_mode = 'none', video_enabled = false WHERE round_id = :id", ['id' => self::ROUND]);

        $crawler = $browser->request('GET', StageWatchScene::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-controller="online-stage-watch"]'));
        $browser->request('GET', StageWatchScene::STATE);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json($browser)['live'] ?? null);
    }

    /**
     * A camera only for the photos, Live video off (venue-parts.md §3 "As built: hosts are heard in every round")
     */
    public function testADayWithoutLiveVideoIsWatchedToo(): void
    {
        $browser = self::createClient();
        StageWatchScene::open($browser->getContainer(), self::HOST);
        $this->connection($browser)->executeStatement("UPDATE online_round SET camera_mode = 'required', video_enabled = false WHERE round_id = :id", ['id' => self::ROUND]);

        $browser->request('GET', StageWatchScene::STATE);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->json($browser)['live'] ?? null);
    }

    public function testADraftIsWatchedOnlyByItsEditors(): void
    {
        $browser = self::createClient();
        StageWatchScene::open($browser->getContainer(), self::HOST, publish: false);

        $browser->request('GET', StageWatchScene::PAGE);
        self::assertResponseStatusCodeSame(404);
        $browser->request('POST', StageWatchScene::TOKEN);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], RealtimeKitHttpMock::requests());

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', StageWatchScene::PAGE);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, self::HOST);
        $crawler = $browser->request('GET', StageWatchScene::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.online-watch-not-public'));
    }

    public function testASpectatorGetsAHiddenKeyOfTheStageMeetingUntilItIsFull(): void
    {
        $browser = self::createClient();
        StageWatchScene::open($browser->getContainer(), self::HOST);

        // Full: RealtimeKit's own count of the meeting (made by the first publisher's key)
        StageWatchScene::openTheMeeting($this->connection($browser));
        $limit = OnlineWatchTokenController::DEFAULT_MAX_SPECTATORS;
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer(['live_participants' => $limit]));
        $browser->request('POST', StageWatchScene::TOKEN);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(['error' => 'stage_full'], $this->json($browser));

        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer(['live_participants' => $limit - 1]));
        $browser->request('POST', StageWatchScene::TOKEN, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertSame([], $browser->getResponse()->headers->getCookies());
        $answer = $this->json($browser);
        self::assertSame(['provider', 'token', 'identity', 'room', 'voices'], array_keys($answer));
        self::assertSame(StageWatchScene::STAGE_ROOM, $answer['room'], 'the public stage meeting - never the hall');
        self::assertSame(['*'], $answer['voices']);
        self::assertIsString($answer['identity']);
        self::assertMatchesRegularExpression('/^s:[0-9a-f]{16}$/', $answer['identity']);
        $requests = RealtimeKitHttpMock::requests();
        $last = end($requests);
        self::assertIsArray($last);
        self::assertSame('viewer', $last['body']['preset_name'] ?? null);
        self::assertSame('Guest', $last['body']['name'] ?? null);

        $browser->request('GET', StageWatchScene::TOKEN);
        self::assertResponseStatusCodeSame(405);
    }

    public function testTheOldStudioAddressesMoveToTheStage(): void
    {
        $browser = self::createClient();
        StageWatchScene::open($browser->getContainer(), self::HOST);

        $browser->request('GET', '/en/online-rounds/' . self::ROUND . '/watch?obs=1');
        self::assertResponseRedirects(StageWatchScene::PAGE . '?day=' . StageWatchScene::DAY . '&obs=1', 302);
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        // The studio's own key is gone - an old page stops asking (watch_view.js: 404 = gone)
        $browser->request('POST', '/en/online-rounds/' . self::ROUND . '/watch/token');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'watch_moved'], $this->json($browser));

        // Spectators off: no public page at either address
        StageWatchScene::allow($browser->getContainer(), false);
        $browser->request('GET', '/en/online-rounds/' . self::ROUND . '/watch');
        self::assertResponseStatusCodeSame(404);
    }

    public function testOnlyTheStagesPeoplePublishIntoTheStageMeeting(): void
    {
        $browser = self::createClient();
        StageWatchScene::open($browser->getContainer(), self::HOST);
        $hostKey = '/online-stage/' . StageWatchScene::COMPETITION . '/public-key';
        $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => 'csrf-token', 'HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_REFERER' => 'http://localhost/'];

        // A host of the event, on its day
        TestingLogin::asPlayer($browser, self::HOST);
        $browser->request('POST', $hostKey, server: $headers, content: (string) json_encode(['day' => StageWatchScene::DAY]));
        self::assertResponseIsSuccessful();
        self::assertSame(StageWatchScene::STAGE_ROOM, $this->json($browser)['room']);
        $browser->request('POST', $hostKey, server: $headers, content: (string) json_encode(['day' => 'hall:' . StageWatchScene::COMPETITION . ':2026-01-01']));
        self::assertResponseStatusCodeSame(422);

        // Not a host
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('POST', $hostKey, server: $headers, content: (string) json_encode(['day' => StageWatchScene::DAY]));
        self::assertResponseStatusCodeSame(403);

        // A participant who does not stand on the stage
        $browser->request('POST', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/stage/public-key');
        self::assertResponseStatusCodeSame(409);
        self::assertSame('not_standing', $this->json($browser)['error'] ?? null);

        // Nora stands on the stage: her key, her `p:` id of the day
        OnlineStageScene::standGuest($browser->getContainer(), self::HOST, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->connection($browser)->executeStatement('UPDATE competition_participant SET online_token = :token WHERE id = :id', ['token' => self::NORA_TOKEN, 'id' => OnlineStageScene::GUEST]);
        $browser->request('POST', '/api/compete/' . self::NORA_TOKEN . '/stage/public-key');
        self::assertResponseIsSuccessful();
        self::assertSame(StageWatchScene::STAGE_ROOM, $this->json($browser)['room']);

        // Spectators off: nobody publishes there
        StageWatchScene::allow($browser->getContainer(), false);
        $browser->request('POST', '/api/compete/' . self::NORA_TOKEN . '/stage/public-key');
        self::assertResponseStatusCodeSame(409);
        self::assertSame('spectators_off', $this->json($browser)['error'] ?? null);
        TestingLogin::asPlayer($browser, self::HOST);
        $browser->request('POST', $hostKey, server: $headers, content: (string) json_encode(['day' => StageWatchScene::DAY]));
        self::assertResponseStatusCodeSame(409);
        self::assertSame('spectators_off', $this->json($browser)['error'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(KernelBrowser $browser): array
    {
        $decoded = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function connection(KernelBrowser $browser): Connection
    {
        return $browser->getContainer()->get(Connection::class);
    }
}
