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
use SpeedPuzzling\Web\Tests\OnlineStage\StageWatchScene;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * `GET /en/online-rounds/{roundId}/watch` (contract phase-1b.md §5 `online_watch`), the round studio's old public watch
 * page: since "Watch the stage" (venue-parts.md §3 "As built: S") a 302 to the day's stage page while the event allows
 * spectators (`?obs=1` kept, a saved OBS source keeps working), a 404 while it does not. Who reaches it
 * (OnlineWatchGate) as before: anybody for a public event, only its editors for a draft, a pending or a rejected one;
 * a round without online timing has none. Its puzzle card read stays (the control room's card reads it). The page
 * itself: OnlineStageWatchControllerTest.
 */
final class OnlineWatchControllerTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string URL = '/en/online-rounds/' . self::ROUND . '/watch';
    // The day's stage page: the hall scope of the round's day (in the round's zone)
    private const string STAGE = '~^/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/stage/watch\?day=hall:' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . ':\d{4}-\d{2}-\d{2}';

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testTheStudiosPageMovedToTheStage(): void
    {
        $browser = self::createClient();
        self::publish($this->connection($browser));
        self::turnRoundVideoOn($this->connection($browser));

        // "Allow spectators" off (the default): no public page
        $browser->request('GET', self::URL);
        self::assertResponseStatusCodeSame(404);

        StageWatchScene::allow($browser->getContainer(), true);
        foreach ([self::URL, '/online-kola/' . self::ROUND . '/sledovat', '/de/online-rounds/' . self::ROUND . '/watch'] as $url) {
            $browser->request('GET', $url);
            self::assertResponseStatusCodeSame(302, $url);
        }

        $browser->request('GET', self::URL);
        self::assertMovedToTheStage($browser, '');
        $response = $browser->getResponse();
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));
        self::assertSame([], $response->headers->getCookies(), 'a guest gets no session for it');

        $browser->request('GET', self::URL . '?obs=1');
        self::assertMovedToTheStage($browser, '&obs=1');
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
        StageWatchScene::allow($browser->getContainer(), true);

        $browser->request('GET', self::URL);
        self::assertResponseStatusCodeSame(404);

        // Olivia takes part, she does not edit it
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', self::URL);
        self::assertResponseStatusCodeSame(404);

        // Its organiser previews it - on the stage page, told who else can see it there
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', self::URL);
        self::assertMovedToTheStage($browser, '');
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

    private static function assertMovedToTheStage(KernelBrowser $browser, string $rest): void
    {
        self::assertResponseStatusCodeSame(302);
        self::assertMatchesRegularExpression(self::STAGE . preg_quote($rest, '~') . '$~', (string) $browser->getResponse()->headers->get('Location'));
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
