<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Controller\OnlineRounds\OnlineWatchController;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * `GET /en/online-rounds/{roundId}/watch` (contract phase-1b.md §5 `online_watch`): the public watch page of a round's
 * studio. Who sees it (OnlineWatchGate): anybody for a public event, only its editors for a draft, a pending or a
 * rejected one; a round without online timing has none. No live video = a page saying so. Never indexed, never
 * cached, `?obs=1` the video alone. The Online Test Cup is a draft with its round's video off (OnlineRoundsFixture) -
 * each test publishes it / turns the video on in its own transaction.
 */
final class OnlineWatchControllerTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string URL = '/en/online-rounds/' . self::ROUND . '/watch';

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testAnybodyWatchesAPublicRoundsStudio(): void
    {
        $browser = self::createClient();
        self::publish($this->connection($browser));
        self::turnRoundVideoOn($this->connection($browser));

        $crawler = $browser->request('GET', self::URL);

        self::assertResponseIsSuccessful();
        $response = $browser->getResponse();
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame('strict-origin-when-cross-origin', $response->headers->get('Referrer-Policy'));
        self::assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        self::assertSame('noindex, nofollow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertCount(0, $crawler->filter('link[rel="canonical"]'), 'never indexed - no canonical either');
        // A guest gets no session for it
        self::assertSame([], $response->headers->getCookies());

        $page = $crawler->filter('[data-controller="online-watch"]');
        self::assertCount(1, $page);
        self::assertSame('Online Test Cup', trim($crawler->filter('.online-watch-event')->text()));
        self::assertSame('Online Round', trim($crawler->filter('h1.online-watch-round')->text()));
        self::assertCount(1, $crawler->filter('.online-watch-curtain'));
        self::assertCount(1, $crawler->filter('.online-watch-clock'));
        self::assertCount(0, $crawler->filter('.online-watch-not-public'));
        self::assertCount(0, $crawler->filter('.online-watch--obs'));

        $urls = self::jsonAttribute($page->attr('data-online-watch-urls-value'));
        self::assertSame('/en/online-rounds/' . self::ROUND . '/watch/token', $urls['token']);
        self::assertSame('/-/time', $urls['time']);
        self::assertSame('/round-stopwatch-state/' . self::ROUND, $urls['state']);
        self::assertSame('/en/online-rounds/' . self::ROUND . '/watch/puzzle', $urls['puzzle']);
        self::assertSame('/round-stopwatch/' . self::ROUND, $page->attr('data-online-watch-topic-value'));
        self::assertSame('false', $page->attr('data-online-watch-obs-value'));

        $stopwatch = self::jsonAttribute($page->attr('data-online-watch-stopwatch-value'));
        self::assertSame(self::ROUND, $stopwatch['roundId']);
        self::assertArrayHasKey('asOfMs', $stopwatch);

        $texts = self::jsonAttribute($page->attr('data-online-watch-texts-value'));
        self::assertSame('Not live yet', $texts['not_live']);
        self::assertIsArray($texts['watching']);
        self::assertSame('Secret puzzle', $texts['puzzle_secret']);
        self::assertArrayHasKey('puzzle_reveal_at', $texts);
        self::assertArrayHasKey('puzzle_pieces', $texts);

        // The compete page's puzzle card inside the page's controller, empty and hidden until its read answers
        $card = $page->filter('.online-watch-puzzle > .compete-puzzle--card[data-puzzle-card="card"]');
        self::assertCount(1, $card);
        self::assertNotNull($card->attr('hidden'));
        self::assertSame('', trim($card->filter('[data-puzzle-card="name"]')->text()));
        self::assertNull($card->filter('[data-puzzle-card="image"]')->attr('src'));

        // The planned start in the round's own zone, named
        self::assertStringContainsString('Planned start:', $crawler->filter('.online-watch-planned')->text());
        self::assertStringContainsString('Central European', $crawler->filter('.online-watch-planned')->text());
    }

    public function testEveryLanguageHasTheRoute(): void
    {
        $browser = self::createClient();
        self::publish($this->connection($browser));
        self::turnRoundVideoOn($this->connection($browser));

        foreach (['/online-kola/' . self::ROUND . '/sledovat', '/de/online-rounds/' . self::ROUND . '/watch', '/ja/online-rounds/' . self::ROUND . '/watch'] as $url) {
            $crawler = $browser->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertCount(1, $crawler->filter('[data-controller="online-watch"]'), $url);
        }
    }

    public function testNoLiveVideoIsAPageSayingSo(): void
    {
        $browser = self::createClient();
        self::publish($this->connection($browser));

        // The round's video is off
        $crawler = $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'No live video for this round');
        self::assertCount(0, $crawler->filter('[data-controller="online-watch"]'));
        self::assertSame('noindex, nofollow', $crawler->filter('meta[name="robots"]')->attr('content'));
        self::assertSame('/en/events/online-test-cup', $crawler->filter('.online-watch-unavailable a.btn')->attr('href'));

        // Under OBS: an empty transparent page instead of the text
        $crawler = $browser->request('GET', self::URL . '?obs=1');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.online-watch--obs[data-watch-state="unavailable"]'));
        self::assertCount(0, $crawler->filter('h1'));

        // No media server (REALTIMEKIT_* empty), the round's video on
        self::ensureKernelShutdown();
        $this->turnLiveVideoOff();
        $browser = self::createClient();
        self::publish($this->connection($browser));
        self::turnRoundVideoOn($this->connection($browser));

        $crawler = $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'No live video for this round');
        self::assertCount(0, $crawler->filter('[data-controller="online-watch"]'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideHiddenEvents(): iterable
    {
        yield 'a draft' => ['UPDATE competition SET is_draft = true WHERE id = :id'];
        yield 'waiting for approval' => ['UPDATE competition SET is_draft = false, approved_at = NULL, approved_by_player_id = NULL WHERE id = :id'];
        yield 'rejected' => ['UPDATE competition SET is_draft = false, rejected_at = ' . TestClock::SQL_NOW . ' WHERE id = :id'];
    }

    #[DataProvider('provideHiddenEvents')]
    public function testAnEventThatIsNotPublicIsOnlyForItsEditors(string $statement): void
    {
        $browser = self::createClient();
        $this->connection($browser)->executeStatement($statement, ['id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP]);
        self::turnRoundVideoOn($this->connection($browser));

        $browser->request('GET', self::URL);
        self::assertResponseStatusCodeSame(404);

        // Olivia takes part, she does not edit it
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', self::URL);
        self::assertResponseStatusCodeSame(404);

        // Its organiser previews it - told who else can see it
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', self::URL);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-controller="online-watch"]'));
        self::assertCount(1, $crawler->filter('.online-watch-not-public'));
    }

    public function testOnlyARoundWithOnlineTimingHasAWatchPage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/online-rounds/' . OfficialResultsFixture::ROUND_GROUP_A . '/watch');
        self::assertResponseStatusCodeSame(404);

        $browser->request('GET', '/en/online-rounds/018d0050-0000-0000-0000-00000000dead/watch');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * `GET …/watch/puzzle` (OnlineWatchPuzzleController): the round's puzzle as a puzzler's state carries it - the
     * same `puzzle` / `puzzleReveal` (OnlineRoundPuzzleWire), never more of a secret one than its piece count, never the
     * pieces question's total. JSON errors like the people read; a draft's: SecretPuzzleRoutesTest / DraftCanaryTest.
     */
    /**
     * A site-wide embargo of the puzzle (`puzzle.hide_until` / `hide_image_until` in the future, not the round's own
     * secret) holds it back on the watch page as on a phone: entirely - nothing of it, not even the piece count; the
     * picture - name and brand, never the picture.
     */
    public function testThePuzzleCardsReadKeepsASiteWideEmbargo(): void
    {
        $browser = self::createClient();
        $connection = $this->connection($browser);
        self::publish($connection);
        $url = self::URL . '/puzzle';
        $later = TestClock::now()->modify('+2 days')->format('Y-m-d H:i:s');
        $read = static function () use ($browser, $url): array {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            $round = self::jsonAttribute($content)['round'] ?? null;
            self::assertIsArray($round);

            return [$round, $content];
        };

        $connection->executeStatement('UPDATE puzzle SET hide_until = :later WHERE id = :id', ['later' => $later, 'id' => PuzzleFixture::PUZZLE_3000]);
        [$round, $content] = $read();
        self::assertNull($round['puzzle']);
        $reveal = $round['puzzleReveal'];
        self::assertIsArray($reveal);
        self::assertSame('name', $reveal['held'] ?? null);
        self::assertArrayHasKey('pieces', $reveal);
        self::assertNull($reveal['pieces'], 'an embargo gives no piece count');
        foreach (['Puzzle 15', PuzzleFixture::EAN_PUZZLE_3000, PuzzleFixture::PUZZLE_3000, '3000', 'piecesTotal'] as $secret) {
            self::assertStringNotContainsString($secret, $content);
        }

        $connection->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = :later WHERE id = :id', ['later' => $later, 'id' => PuzzleFixture::PUZZLE_3000]);
        [$round, $content] = $read();
        $puzzle = $round['puzzle'];
        self::assertIsArray($puzzle);
        self::assertSame('Puzzle 15', $puzzle['name'] ?? null);
        self::assertArrayHasKey('imageUrl', $puzzle);
        self::assertNull($puzzle['imageUrl'], 'never the picture');
        $reveal = $round['puzzleReveal'];
        self::assertIsArray($reveal);
        self::assertSame('image', $reveal['held'] ?? null);
        self::assertStringNotContainsString('preset:', $content);
    }

    /**
     * The read has a limit of its own per client IP (`online_watch_puzzle_ip`) - the people read's being used up
     * does not stop it, its own does: 429 + Retry-After
     */
    public function testThePuzzleCardsReadHasALimitOfItsOwn(): void
    {
        $browser = self::createClient();
        self::publish($this->connection($browser));
        $ip = '198.51.100.' . random_int(1, 254);
        $read = static function () use ($browser, $ip): int {
            $browser->request('GET', self::URL . '/puzzle', server: ['REMOTE_ADDR' => $ip]);

            return $browser->getResponse()->getStatusCode();
        };
        $limiters = [];

        try {
            foreach (['online_watch_people_ip' => 200, 'online_watch_puzzle_ip' => 429] as $name => $expected) {
                $factory = $browser->getContainer()->get('online_rate_limiter.' . $name);
                self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);
                $limiter = $factory->create($ip);
                $limiters[] = $limiter;
                $limiter->consume($limiter->consume(0)->getRemainingTokens());
                self::assertSame($expected, $read(), $name);
            }

            self::assertSame('rate_limited', self::jsonAttribute((string) $browser->getResponse()->getContent())['error'] ?? null);
            self::assertGreaterThanOrEqual(1, (int) $browser->getResponse()->headers->get('Retry-After'));
        } finally {
            foreach ($limiters as $limiter) {
                $limiter->reset();
            }
        }
    }

    public function testThePuzzleCardsReadIsWhatAPuzzlerSees(): void
    {
        $browser = self::createClient();
        $url = self::URL . '/puzzle';

        $browser->request('GET', $url);
        self::assertResponseStatusCodeSame(404, 'a draft');
        self::assertSame('not_found', self::jsonAttribute((string) $browser->getResponse()->getContent())['error'] ?? null);

        // The control room's card reads it too: its organisers see a draft's (the same answer - the public rule)
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful('an organiser of the draft');
        $round = self::jsonAttribute((string) $browser->getResponse()->getContent())['round'] ?? null;
        self::assertIsArray($round);
        self::assertSame(['puzzle', 'puzzleReveal', 'startedAtMs'], array_keys($round));
        $browser->getCookieJar()->clear();

        self::publish($this->connection($browser));
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        $answer = self::jsonAttribute((string) $browser->getResponse()->getContent());
        $round = $answer['round'] ?? null;
        self::assertIsArray($round);
        self::assertSame(['puzzle', 'puzzleReveal', 'startedAtMs'], array_keys($round));
        self::assertIsInt($answer['serverNowMs'] ?? null);
        $puzzle = $round['puzzle'];
        self::assertIsArray($puzzle);
        self::assertSame('Puzzle 15', $puzzle['name'] ?? null);
        self::assertSame(3000, $puzzle['pieces'] ?? null);
        self::assertNull($round['puzzleReveal']);

        // Hidden entirely, revealed by hand: the piece count, nothing else of it
        $this->connection($browser)->executeStatement(
            "UPDATE competition_round_puzzle SET hide_until_round_starts = true, hide_mode = 'entirely', reveal_mode = 'manual', reveal_at = NULL WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_PUZZLE_ONLINE_SOLO],
        );
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        $round = self::jsonAttribute($content)['round'] ?? null;
        self::assertIsArray($round);
        self::assertNull($round['puzzle']);
        self::assertSame(['held' => 'name', 'atMs' => null, 'atGo' => false, 'pieces' => 3000], $round['puzzleReveal']);
        foreach (['Puzzle 15', PuzzleFixture::EAN_PUZZLE_3000, PuzzleFixture::PUZZLE_3000, 'piecesTotal'] as $secret) {
            self::assertStringNotContainsString($secret, $content);
        }

        $browser->request('GET', '/en/online-rounds/' . OfficialResultsFixture::ROUND_GROUP_A . '/watch/puzzle');
        self::assertResponseStatusCodeSame(404);
        self::assertSame('round_not_online', self::jsonAttribute((string) $browser->getResponse()->getContent())['error'] ?? null);
    }

    public function testTheObsViewIsTheVideoAlone(): void
    {
        $browser = self::createClient();
        self::publish($this->connection($browser));
        self::turnRoundVideoOn($this->connection($browser));

        $crawler = $browser->request('GET', self::URL . '?obs=1');

        self::assertResponseIsSuccessful();
        $page = $crawler->filter('[data-controller="online-watch"]');
        self::assertCount(1, $page);
        self::assertStringContainsString('online-watch--obs', (string) $page->attr('class'));
        self::assertSame('true', $page->attr('data-online-watch-obs-value'));
        self::assertCount(1, $crawler->filter('.online-watch-stage'));

        // Nothing over or around the video: no bar, no curtain, no buttons, no clock, no site header or footer
        foreach (['.online-watch-bar', '.online-watch-curtain', '.online-watch-sound', '.online-watch-mute', '.online-watch-clock', '.compete-puzzle', 'header.sticky-top', 'footer.site-footer'] as $selector) {
            self::assertCount(0, $crawler->filter($selector), $selector);
        }

        self::assertStringContainsString('background:transparent!important', (string) $browser->getResponse()->getContent());
    }

    public function testTheOrganisersYoutubeStreamIsOfferedForAFullStudio(): void
    {
        $browser = self::createClient();
        self::publish($this->connection($browser));
        self::turnRoundVideoOn($this->connection($browser));

        $crawler = $browser->request('GET', self::URL);
        self::assertCount(0, $crawler->filter('[data-online-watch-target="youtube"]'), 'none set - none offered');

        $this->connection($browser)->update('online_round', ['youtube_url' => 'https://www.youtube.com/live/abc123'], ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);
        $crawler = $browser->request('GET', self::URL);
        $link = $crawler->filter('[data-online-watch-target="youtube"]');
        self::assertCount(1, $link);
        self::assertSame('https://www.youtube.com/live/abc123', $link->attr('href'));
        self::assertSame('noopener noreferrer', $link->attr('rel'));

        // Never anything else than YouTube over https
        $this->connection($browser)->update('online_round', ['youtube_url' => 'javascript:alert(1)'], ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);
        $crawler = $browser->request('GET', self::URL);
        self::assertCount(0, $crawler->filter('[data-online-watch-target="youtube"]'));
    }

    /**
     * @return iterable<string, array{null|string, null|string}>
     */
    public static function provideYoutubeAddresses(): iterable
    {
        yield 'none' => [null, null];
        yield 'a live stream' => ['https://www.youtube.com/live/abc123', 'https://www.youtube.com/live/abc123'];
        yield 'a video' => ['https://youtube.com/watch?v=abc123', 'https://youtube.com/watch?v=abc123'];
        yield 'the phone site' => ['https://m.youtube.com/watch?v=abc123', 'https://m.youtube.com/watch?v=abc123'];
        yield 'a short link' => ['https://youtu.be/abc123', 'https://youtu.be/abc123'];
        yield 'plain http' => ['http://www.youtube.com/live/abc123', null];
        yield 'another site' => ['https://www.twitch.tv/somebody', null];
        yield 'a look-alike host' => ['https://youtube.com.example.org/live', null];
        yield 'a host ending like it' => ['https://notyoutube.com/live', null];
        yield 'credentials' => ['https://user:pass@www.youtube.com/live/abc', null];
        yield 'a script' => ['javascript:alert(1)', null];
        yield 'no address' => ['youtube', null];
    }

    #[DataProvider('provideYoutubeAddresses')]
    public function testOnlyAYoutubeAddressOverHttpsIsLinked(null|string $stored, null|string $linked): void
    {
        self::assertSame($linked, OnlineWatchController::youtubeLink($stored));
    }

    private static function publish(Connection $connection): void
    {
        $connection->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function jsonAttribute(null|string $value): array
    {
        $decoded = json_decode((string) $value, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function connection(KernelBrowser $browser): Connection
    {
        return $browser->getContainer()->get(Connection::class);
    }
}
