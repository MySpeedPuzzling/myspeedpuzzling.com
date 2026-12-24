<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineBroadcast;

use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\OnlineBroadcast\BroadcastWatchScene;
use SpeedPuzzling\Web\Tests\OnlineStage\StageWatchScene;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Watch the broadcast" (venue-parts.md §3 "As built: B"): the organiser's YouTube stream beside our live results - a
 * still picture and a Play button until a tap (no YouTube player or script in the page), only while the Broadcast is on
 * with a link; the director's YouTube card; the old studio address leading to it when spectators are not allowed.
 */
final class OnlineBroadcastWatchTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string HOST = PlayerFixture::PLAYER_ADMIN;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testAnybodyWatchesTheOrganisersStreamBesideTheResults(): void
    {
        $browser = self::createClient();
        BroadcastWatchScene::open($browser->getContainer(), self::HOST);

        $crawler = $browser->request('GET', BroadcastWatchScene::PAGE);
        self::assertResponseIsSuccessful();
        $response = $browser->getResponse();
        $html = (string) $response->getContent();
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        self::assertSame('strict-origin-when-cross-origin', $response->headers->get('Referrer-Policy'));
        self::assertSame('Watch the broadcast', trim($crawler->filter('h1')->text()));
        self::assertCount(1, $crawler->filter('.online-watch-home.web-back'));
        self::assertCount(0, $crawler->filter('.online-watch-not-public'));

        // Performance first: YouTube's still and a Play button - no player, no YouTube script before a tap
        self::assertSame('https://i.ytimg.com/vi/' . BroadcastWatchScene::VIDEO . '/hqdefault.jpg', $crawler->filter('.broadcast-watch-still')->attr('src'));
        self::assertCount(1, $crawler->filter('button.broadcast-watch-facade[data-action="online-broadcast-watch#play"]'));
        self::assertCount(0, $crawler->filter('iframe'));
        self::assertStringNotContainsString('youtube.com/iframe_api', $html);
        self::assertStringNotContainsString('<script src="https://www.youtube', $html);
        self::assertStringStartsWith('Live results', trim($crawler->filter('.broadcast-watch-results .fold-title')->text()));
        self::assertSame('Our results can be ahead of the video.', trim($crawler->filter('.broadcast-watch-results .fold-note')->text()));
        $controller = $crawler->filter('[data-controller="online-broadcast-watch"]');
        self::assertCount(1, $controller);
        self::assertSame(BroadcastWatchScene::VIDEO, $controller->attr('data-online-broadcast-watch-video-value'));
        foreach (['urls', 'topics', 'texts'] as $value) {
            json_decode((string) $controller->attr("data-online-broadcast-watch-{$value}-value"), flags: JSON_THROW_ON_ERROR);
        }
        self::assertSame([], RealtimeKitHttpMock::requests(), 'YouTube serves the video - nothing of RealtimeKit');

        // The state: the video, the round's clock, the results
        $browser->request('GET', BroadcastWatchScene::STATE);
        self::assertResponseIsSuccessful();
        $state = $this->json($browser);
        self::assertSame(['video', 'round', 'results', 'serverNowMs'], array_keys($state));
        self::assertSame(BroadcastWatchScene::VIDEO, $state['video']);
        self::assertIsArray($state['round']);
        self::assertSame(['name', 'clock'], array_keys($state['round']));
        self::assertIsArray($state['results']);
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        // "Allow spectators" decides nothing here: the stage watch and the broadcast watch are two pages
        StageWatchScene::allow($browser->getContainer(), true);
        $browser->request('GET', BroadcastWatchScene::PAGE);
        self::assertResponseIsSuccessful();
    }

    public function testThePageExistsOnlyWhileTheBroadcastIsOnWithALink(): void
    {
        $browser = self::createClient();
        BroadcastWatchScene::open($browser->getContainer(), self::HOST, link: null);

        foreach ([[true, null], [false, BroadcastWatchScene::LINK]] as [$broadcast, $link]) {
            BroadcastWatchScene::stream($browser->getContainer(), $broadcast, $link);
            $crawler = $browser->request('GET', BroadcastWatchScene::PAGE);
            self::assertResponseStatusCodeSame(404);
            self::assertCount(1, $crawler->filter('[data-broadcast-watch="closed"]'));
            self::assertSame('No broadcast to watch', trim($crawler->filter('h1')->text()));
            self::assertSame('/en/events/online-test-cup', $crawler->filter('.one-thing-button')->attr('href'));
            self::assertStringNotContainsString('ytimg', (string) $browser->getResponse()->getContent());

            $browser->request('GET', BroadcastWatchScene::STATE);
            self::assertResponseStatusCodeSame(404);
            self::assertSame(['error' => 'not_found'], $this->json($browser));
        }
    }

    public function testADraftIsWatchedOnlyByItsEditors(): void
    {
        $browser = self::createClient();
        BroadcastWatchScene::open($browser->getContainer(), self::HOST, publish: false);

        $browser->request('GET', BroadcastWatchScene::PAGE);
        self::assertResponseStatusCodeSame(404);
        $browser->request('GET', BroadcastWatchScene::STATE);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', BroadcastWatchScene::PAGE);
        self::assertResponseStatusCodeSame(404);

        TestingLogin::asPlayer($browser, self::HOST);
        $crawler = $browser->request('GET', BroadcastWatchScene::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.online-watch-not-public'));
    }

    public function testTheOldStudioAddressLeadsToTheBroadcastWhenSpectatorsAreNotAllowed(): void
    {
        $browser = self::createClient();
        BroadcastWatchScene::open($browser->getContainer(), self::HOST);

        $browser->request('GET', '/en/online-rounds/' . self::ROUND . '/watch');
        self::assertResponseRedirects(BroadcastWatchScene::PAGE . '?day=' . BroadcastWatchScene::DAY, 302);
        // A saved OBS browser source never gets YouTube
        $browser->request('GET', '/en/online-rounds/' . self::ROUND . '/watch?obs=1');
        self::assertResponseStatusCodeSame(404);

        // Spectators allowed: the stage wins
        StageWatchScene::allow($browser->getContainer(), true);
        $browser->request('GET', '/en/online-rounds/' . self::ROUND . '/watch');
        self::assertResponseRedirects(StageWatchScene::PAGE . '?day=' . StageWatchScene::DAY, 302);

        // Neither: no public page
        StageWatchScene::allow($browser->getContainer(), false);
        BroadcastWatchScene::stream($browser->getContainer(), true, null);
        $browser->request('GET', '/en/online-rounds/' . self::ROUND . '/watch');
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheDirectorSetsAndRemovesTheYoutubeLink(): void
    {
        $browser = self::createClient();
        BroadcastWatchScene::open($browser->getContainer(), self::HOST, link: null);

        // Only the event's organisers
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->postLink($browser, BroadcastWatchScene::LINK);
        self::assertResponseStatusCodeSame(403);

        TestingLogin::asPlayer($browser, self::HOST);
        $crawler = $browser->request('GET', '/en/online-competitions/' . BroadcastWatchScene::COMPETITION . '/broadcast');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-online-broadcast-target="youtubeInput"]'));
        $urls = json_decode((string) $crawler->filter('[data-controller="online-broadcast"]')->attr('data-online-broadcast-urls-value'), true);
        self::assertIsArray($urls);
        self::assertSame(BroadcastWatchScene::YOUTUBE, $urls['youtube'] ?? null);

        // Not a YouTube video: refused with the reason, nothing kept
        foreach (['https://example.com/watch?v=' . BroadcastWatchScene::VIDEO, 'https://www.youtube.com/@channel', 'javascript:alert(1)'] as $wrong) {
            $this->postLink($browser, $wrong);
            self::assertResponseStatusCodeSame(422, $wrong);
            self::assertSame('not_youtube', $this->json($browser)['error'] ?? null);
        }

        // A live link in any of YouTube's shapes is kept as one plain watch link
        $this->postLink($browser, 'youtu.be/' . BroadcastWatchScene::VIDEO . '?si=shared');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame(['youtube' => ['url' => BroadcastWatchScene::LINK, 'watchUrl' => 'http://localhost' . BroadcastWatchScene::PAGE]], $this->withoutHost($this->json($browser)));
        $browser->request('GET', BroadcastWatchScene::PAGE);
        self::assertResponseIsSuccessful();

        // Removed: the page goes at once
        $this->postLink($browser, '');
        self::assertResponseIsSuccessful();
        self::assertSame(['youtube' => ['url' => null, 'watchUrl' => null]], $this->json($browser));
        $browser->request('GET', BroadcastWatchScene::PAGE);
        self::assertResponseStatusCodeSame(404);

        // The Broadcast off: refused
        BroadcastWatchScene::stream($browser->getContainer(), false, null);
        $this->postLink($browser, BroadcastWatchScene::LINK);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('broadcast_off', $this->json($browser)['error'] ?? null);
    }

    private function postLink(KernelBrowser $browser, string $url): void
    {
        $browser->request('POST', BroadcastWatchScene::YOUTUBE, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_REFERER' => 'http://localhost/',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: json_encode(['url' => $url], JSON_THROW_ON_ERROR));
    }

    /**
     * The watch link may be absolute or a path: compared as an absolute one
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private function withoutHost(array $answer): array
    {
        $youtube = $answer['youtube'] ?? null;

        if (is_array($youtube) && is_string($youtube['watchUrl'] ?? null) && str_starts_with($youtube['watchUrl'], '/')) {
            $youtube['watchUrl'] = 'http://localhost' . $youtube['watchUrl'];
            $answer['youtube'] = $youtube;
        }

        return $answer;
    }

    /**
     * @return array<string, mixed>
     */
    private function json(KernelBrowser $browser): array
    {
        $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        /** @var array<string, mixed> $answer */
        return $answer;
    }
}
