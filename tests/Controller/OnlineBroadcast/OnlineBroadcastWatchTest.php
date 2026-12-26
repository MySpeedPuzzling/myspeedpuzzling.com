<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineBroadcast;

use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\OnlineBroadcast\BroadcastWatchScene;
use SpeedPuzzling\Web\Tests\OnlineStage\StageWatchScene;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Tests\TestDouble\YoutubeOembedHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Watch the broadcast" (venue-parts.md §3 "As built: B"): the organiser's YouTube stream beside our live results - a
 * still picture and a Play button until a tap (no YouTube player or script in the page), only while the Broadcast is on
 * with a link; the director's YouTube card and its oEmbed check (a stream with embedding off is kept and linked out to,
 * an unknown video refused); the old studio address leading to it when spectators are not allowed.
 */
final class OnlineBroadcastWatchTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string HOST = PlayerFixture::PLAYER_ADMIN;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    // Made-up videos for the oEmbed answers YouTube gives (YoutubeEmbedCheck)
    private const string NO_EMBED = 'NoEmbed0001';
    private const string PRIVATE = 'Private0001';

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
        YoutubeOembedHttpMock::reset();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();
        YoutubeOembedHttpMock::reset();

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
        self::assertCount(1, $crawler->filter('button.broadcast-watch-facade[data-action="online-broadcast-watch#play"]:not([hidden])'));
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
        self::assertSame(['video', 'embeddable', 'round', 'results', 'serverNowMs'], array_keys($state));
        self::assertSame(BroadcastWatchScene::VIDEO, $state['video']);
        self::assertTrue($state['embeddable']);
        self::assertCount(0, $crawler->filter('a.broadcast-watch-out:not([hidden])'));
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
        self::assertSame(['youtube' => ['url' => BroadcastWatchScene::LINK, 'watchUrl' => 'http://localhost' . BroadcastWatchScene::PAGE, 'embeddable' => true], 'check' => 'embeddable'], $this->withoutHost($this->json($browser)));
        // Only the plain watch link went to YouTube - never the pasted `si` token
        self::assertSame(['https://www.youtube.com/oembed?url=https://www.youtube.com/watch%3Fv%3D' . BroadcastWatchScene::VIDEO . '&format=json'], array_column(YoutubeOembedHttpMock::requests(), 'url'));
        $browser->request('GET', BroadcastWatchScene::PAGE);
        self::assertResponseIsSuccessful();

        // Removed: the page goes at once
        $this->postLink($browser, '');
        self::assertResponseIsSuccessful();
        self::assertSame(['youtube' => ['url' => null, 'watchUrl' => null, 'embeddable' => null], 'check' => null], $this->json($browser));
        self::assertCount(1, YoutubeOembedHttpMock::requests(), 'Removing asks YouTube nothing');
        $browser->request('GET', BroadcastWatchScene::PAGE);
        self::assertResponseStatusCodeSame(404);

        // The Broadcast off: refused
        BroadcastWatchScene::stream($browser->getContainer(), false, null);
        $this->postLink($browser, BroadcastWatchScene::LINK);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('broadcast_off', $this->json($browser)['error'] ?? null);
    }

    public function testAStreamWithEmbeddingOffIsKeptAndTheWatchPageLinksOutToYoutube(): void
    {
        $browser = self::createClient();
        BroadcastWatchScene::open($browser->getContainer(), self::HOST, link: null);
        TestingLogin::asPlayer($browser, self::HOST);
        YoutubeOembedHttpMock::answerWith(self::NO_EMBED, 401);

        $this->postLink($browser, 'https://www.youtube.com/live/' . self::NO_EMBED);
        self::assertResponseIsSuccessful();
        $answer = $this->withoutHost($this->json($browser));
        self::assertSame('embedding_off', $answer['check'] ?? null);
        self::assertSame(['url' => 'https://www.youtube.com/watch?v=' . self::NO_EMBED, 'watchUrl' => 'http://localhost' . BroadcastWatchScene::PAGE, 'embeddable' => false], $answer['youtube'] ?? null);

        // The director's card has the steps (shown by the script while `embeddable` is false)
        $crawler = $browser->request('GET', '/en/online-competitions/' . BroadcastWatchScene::COMPETITION . '/broadcast');
        self::assertResponseIsSuccessful();
        $steps = $crawler->filter('[data-online-broadcast-target="youtubeEmbeddingOff"]');
        self::assertCount(1, $steps);
        self::assertNotNull($steps->attr('hidden'));
        self::assertStringContainsString('Allow embedding', $steps->text());
        self::assertCount(1, $steps->filter('button[data-action="online-broadcast#recheckYoutube"]'));

        // The watch page: the still links out to YouTube, no Play button, no player - for anybody
        $browser->getCookieJar()->clear();
        $crawler = $browser->request('GET', BroadcastWatchScene::PAGE);
        self::assertResponseIsSuccessful();
        $out = $crawler->filter('a.broadcast-watch-out[data-online-broadcast-watch-target="out"]');
        self::assertCount(1, $out);
        self::assertNull($out->attr('hidden'));
        self::assertSame('https://www.youtube.com/watch?v=' . self::NO_EMBED, $out->attr('href'));
        self::assertSame('_blank', $out->attr('target'));
        self::assertSame('noopener noreferrer', $out->attr('rel'));
        self::assertSame('Watch on YouTube', trim($out->filter('.broadcast-watch-out-button')->text()));
        self::assertNotNull($crawler->filter('button.broadcast-watch-facade')->attr('hidden'));
        self::assertSame('false', $crawler->filter('[data-controller="online-broadcast-watch"]')->attr('data-online-broadcast-watch-embeddable-value'));
        self::assertCount(0, $crawler->filter('iframe'));
        $browser->request('GET', BroadcastWatchScene::STATE);
        self::assertFalse($this->json($browser)['embeddable'] ?? null);

        // YouTube unreachable when the same link is saved again: the verdict it had stays
        TestingLogin::asPlayer($browser, self::HOST);
        YoutubeOembedHttpMock::answerWith(self::NO_EMBED, YoutubeOembedHttpMock::DOWN);
        $this->postLink($browser, 'https://www.youtube.com/watch?v=' . self::NO_EMBED);
        self::assertResponseIsSuccessful();
        $answer = $this->json($browser);
        self::assertSame('unchecked', $answer['check'] ?? null);
        self::assertIsArray($answer['youtube'] ?? null);
        self::assertFalse($answer['youtube']['embeddable']);

        // "Allow embedding" turned on, "Check again" = the same link saved again: the page plays it once more
        YoutubeOembedHttpMock::answerWith(self::NO_EMBED, 200);
        $this->postLink($browser, 'https://www.youtube.com/watch?v=' . self::NO_EMBED);
        self::assertResponseIsSuccessful();
        $answer = $this->json($browser);
        self::assertSame('embeddable', $answer['check'] ?? null);
        self::assertIsArray($answer['youtube'] ?? null);
        self::assertTrue($answer['youtube']['embeddable']);
        $crawler = $browser->request('GET', BroadcastWatchScene::PAGE);
        self::assertNull($crawler->filter('button.broadcast-watch-facade')->attr('hidden'));
        self::assertNotNull($crawler->filter('a.broadcast-watch-out')->attr('hidden'));
        $browser->request('GET', BroadcastWatchScene::STATE);
        self::assertTrue($this->json($browser)['embeddable'] ?? null);
    }

    public function testWhateverYoutubeAnswersTheLinkIsKeptWithAWarning(): void
    {
        $browser = self::createClient();
        BroadcastWatchScene::open($browser->getContainer(), self::HOST, link: null);
        TestingLogin::asPlayer($browser, self::HOST);

        // The card has the words for each answer (the script picks them by the answer's `check`)
        $crawler = $browser->request('GET', '/en/online-competitions/' . BroadcastWatchScene::COMPETITION . '/broadcast');
        $texts = json_decode((string) $crawler->filter('[data-controller="online-broadcast"]')->attr('data-online-broadcast-texts-value'), true);
        self::assertIsArray($texts);
        self::assertSame("Saved, but YouTube doesn't know this video yet - check the link.", $texts['youtube_check_not_found'] ?? null);

        // Not known to YouTube (400 or 404 for unknown ids - or a stream made seconds ago, a brief or regional answer):
        // kept, never refused - a director setting up before a show is never blocked; the page keeps its player
        foreach (['Unknown0400' => 400, 'Unknown0404' => 404] as $video => $status) {
            YoutubeOembedHttpMock::answerWith($video, $status);
            $this->postLink($browser, 'https://youtu.be/' . $video);
            self::assertResponseIsSuccessful();
            $answer = $this->json($browser);
            self::assertSame('not_found', $answer['check'] ?? null);
            self::assertIsArray($answer['youtube'] ?? null);
            self::assertSame('https://www.youtube.com/watch?v=' . $video, $answer['youtube']['url']);
            self::assertNull($answer['youtube']['embeddable']);
            $crawler = $browser->request('GET', BroadcastWatchScene::PAGE);
            self::assertResponseIsSuccessful();
            self::assertNull($crawler->filter('button.broadcast-watch-facade')->attr('hidden'));
        }

        // Private (a stream may stay private until the show): kept, said once, the page keeps its player
        YoutubeOembedHttpMock::answerWith(self::PRIVATE, 403);
        $this->postLink($browser, 'https://youtu.be/' . self::PRIVATE);
        self::assertResponseIsSuccessful();
        $answer = $this->json($browser);
        self::assertSame('private', $answer['check'] ?? null);
        self::assertIsArray($answer['youtube'] ?? null);
        self::assertNull($answer['youtube']['embeddable']);
        $crawler = $browser->request('GET', BroadcastWatchScene::PAGE);
        self::assertResponseIsSuccessful();
        self::assertNull($crawler->filter('button.broadcast-watch-facade')->attr('hidden'));

        // YouTube unreachable for a new link: kept without a verdict, never a refusal
        YoutubeOembedHttpMock::answerWith(BroadcastWatchScene::VIDEO, YoutubeOembedHttpMock::DOWN);
        $this->postLink($browser, BroadcastWatchScene::LINK);
        self::assertResponseIsSuccessful();
        $answer = $this->json($browser);
        self::assertSame('unchecked', $answer['check'] ?? null);
        self::assertIsArray($answer['youtube'] ?? null);
        self::assertSame(BroadcastWatchScene::LINK, $answer['youtube']['url']);
        self::assertNull($answer['youtube']['embeddable']);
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
