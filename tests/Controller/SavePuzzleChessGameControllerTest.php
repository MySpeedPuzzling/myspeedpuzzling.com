<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\PuzzleChessGameSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class SavePuzzleChessGameControllerTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testTheSwitchComesBeforeTheSignIn(): void
    {
        $game = PuzzleChessGameSeeding::game([PlayerFixture::PLAYER_ADMIN], []);

        // Off, nobody is told that there is such an address, a guest neither
        foreach (['nobody' => [404, 404, 404], 'admins' => [404, 404, 200]] as $setting => $expected) {
            foreach ([null, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN] as $i => $player) {
                self::assertSame($expected[$i], $this->send($this->browser($player, $setting), $game)[0], $setting . ' ' . $player);
            }
        }

        $browser = $this->browser(null);
        $this->send($browser, $game);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));
    }

    public function testAGameIsKeptOnceHoweverOftenItIsSent(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);
        $game = PuzzleChessGameSeeding::game(
            [PlayerFixture::PLAYER_REGULAR, ['name' => "  Grandma\u{0000} Ann "]],
            [PlayerFixture::PLAYER_WITH_STRIPE, ['playerId' => '018d0000-0000-0000-0000-0000000000ff', 'name' => 'Gone since']],
            PuzzleFixture::PUZZLE_500_01,
        );

        foreach ([1, 2] as $try) {
            self::assertSame([200, ['ok' => true, 'puzzleLeftOut' => false]], $this->send($browser, $game), 'try ' . $try);
        }

        $row = $this->database()->fetchAssociative('SELECT saved_by_id, puzzle_id, winner, used_ms_0, used_ms_1, started_at, ended_at FROM puzzle_chess_game WHERE id = ?', [$game['id']]);
        $start = TestClock::now()->modify('-10 minutes');
        self::assertSame([
            'saved_by_id' => PlayerFixture::PLAYER_REGULAR,
            'puzzle_id' => PuzzleFixture::PUZZLE_500_01,
            'winner' => 1,
            'used_ms_0' => 65_000,
            'used_ms_1' => 40_000,
            'started_at' => $start->format('Y-m-d H:i:s'),
            'ended_at' => $start->modify('+110 seconds')->format('Y-m-d H:i:s'),
        ], $row);
        // What the phone called an account is not kept beside the account
        self::assertSame([
            [0, PlayerFixture::PLAYER_REGULAR, null],
            [0, null, 'Grandma Ann'],
            [1, PlayerFixture::PLAYER_WITH_STRIPE, null],
            [1, null, 'Gone since'],
        ], $this->people($game['id']));
    }

    public function testAnotherGameUnderAKnownIdIsNotToldAnything(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);
        $game = PuzzleChessGameSeeding::game([PlayerFixture::PLAYER_REGULAR], [['name' => 'Ann']]);
        self::assertSame(200, $this->send($browser, $game)[0]);

        $longer = $game;
        $longer['entries'][1]['tookMs'] = 64_000;
        self::assertSame([409, ['ok' => false]], $this->send($browser, $longer));

        // The same game of somebody else's phone, they are one of the people even
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $theirs = PuzzleChessGameSeeding::game([PlayerFixture::PLAYER_WITH_STRIPE], [['name' => 'Ann']], id: $game['id']);
        self::assertSame([409, ['ok' => false]], $this->send($browser, $theirs));
        self::assertSame([[0, PlayerFixture::PLAYER_REGULAR, null], [1, null, 'Ann']], $this->people($game['id']));
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('provideGamesThatAreRefused')]
    public function testAGameThatCannotBeIsRefused(string $reason, array $change): void
    {
        /** @var array<string, mixed> $game */
        $game = array_replace_recursive(PuzzleChessGameSeeding::game([PlayerFixture::PLAYER_REGULAR], [['name' => 'Ann']]), $change);
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);

        self::assertSame([422, ['ok' => false, 'reason' => $reason]], $this->send($browser, $game));
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM puzzle_chess_game'));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function provideGamesThatAreRefused(): iterable
    {
        yield 'no id' => ['id', ['id' => 'mine']];
        yield 'a page of another time' => ['version', ['v' => 2]];
        yield 'another start than its first tap' => ['started', ['startedAtMs' => 5]];
        yield 'not over' => ['standing', ['entries' => [3 => ['type' => 'go']]]];
        yield 'a tap that cannot be' => ['standing', ['entries' => [1 => ['side' => 1]]]];
        yield 'an unknown tap' => ['entry', ['entries' => [1 => ['type' => 'jump']]]];
        yield 'one move of two days' => ['stretch', ['entries' => [1 => ['tookMs' => 172_800_000]]]];
        yield 'two phones' => ['two_phones', ['entries' => [1 => ['by' => 0]]]];
        yield 'a limit of four hours' => ['limit', ['sides' => [['limitMs' => 14_400_000]]]];
        yield 'a player who is no player' => ['person', ['sides' => [1 => ['people' => [['playerId' => 'Ann']]]]]];
        yield 'the same account twice' => ['people', ['sides' => [1 => ['people' => [['playerId' => PlayerFixture::PLAYER_REGULAR]]]]]];
        yield 'a game of others' => ['not_theirs', ['sides' => [['people' => [['playerId' => PlayerFixture::PLAYER_WITH_STRIPE]]]]]];
        yield 'nobody signed in played' => ['not_theirs', ['sides' => [['people' => [['playerId' => null]]]]]];
        yield 'more than fifteen people' => ['people', ['sides' => [1 => ['people' => array_fill(0, 15, ['name' => 'Ann'])]]]];
        yield 'older than thirty days' => ['moment', self::startedAt(TestClock::now()->modify('-31 days'))];
        yield 'two days ahead' => ['moment', self::startedAt(TestClock::now()->modify('+2 days'))];
    }

    public function testWhatIsNoGameAtAllIsRefused(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);

        foreach (['' => 'id', 'null' => 'id', '[]' => 'id', '{"id":' => 'id', str_repeat(' ', 500_001) => 'size'] as $body => $reason) {
            $browser->request('POST', '/api/puzzle-chess', server: ['CONTENT_TYPE' => 'application/json'], content: (string) $body);
            self::assertResponseStatusCodeSame(422);
            self::assertSame(['ok' => false, 'reason' => $reason], json_decode((string) $browser->getResponse()->getContent(), true));
        }
    }

    /**
     * The times come from the taps alone, the day is held at today
     */
    public function testAPhoneWhoseClockIsFast(): void
    {
        $game = PuzzleChessGameSeeding::game([PlayerFixture::PLAYER_REGULAR], [], startedAt: TestClock::now()->modify('+10 minutes'));
        self::assertSame(200, $this->send($this->browser(PlayerFixture::PLAYER_REGULAR), $game)[0]);

        $now = TestClock::now()->format('Y-m-d H:i:s');
        self::assertSame(
            ['started_at' => $now, 'ended_at' => $now, 'used_ms_0' => 65_000, 'used_ms_1' => 40_000],
            $this->database()->fetchAssociative('SELECT started_at, ended_at, used_ms_0, used_ms_1 FROM puzzle_chess_game WHERE id = ?', [$game['id']]),
        );
        // Nobody was written down on the amber side
        self::assertSame([[0, PlayerFixture::PLAYER_REGULAR, null], [1, null, null]], $this->people($game['id']));
    }

    /**
     * Forgotten for weeks with a clock running. Only so much time fits in the database
     */
    public function testAGameLongerThanItsColumn(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);

        foreach ([24 => 200, 25 => 422] as $days => $status) {
            $game = PuzzleChessGameSeeding::game([PlayerFixture::PLAYER_REGULAR], [], startedAt: TestClock::now()->modify('-29 days'));
            $entries = [$game['entries'][0]];

            for ($day = 1; $day <= $days; $day++) {
                $atMs = $game['startedAtMs'] + $day * 86_400_000;
                $entries[] = ['step' => count($entries), 'by' => null, 'atMs' => $atMs, 'type' => 'turn', 'side' => 0, 'tookMs' => 86_400_000];
                $entries[] = ['step' => count($entries), 'by' => null, 'atMs' => $atMs, 'type' => 'turn', 'side' => 1, 'tookMs' => 0];
            }

            $entries[] = ['step' => count($entries), 'by' => null, 'atMs' => $atMs, 'type' => 'pause', 'tookMs' => 0];
            $entries[] = ['step' => count($entries), 'by' => null, 'atMs' => $atMs, 'type' => 'finish'];

            self::assertSame($status, $this->send($browser, [...$game, 'entries' => $entries])[0], $days . ' days');
        }
    }

    public function testALateRetryOfAKeptGameStillGetsItsAnswer(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);
        $game = PuzzleChessGameSeeding::game([PlayerFixture::PLAYER_REGULAR], [], startedAt: TestClock::now()->modify('-29 days'));
        self::assertSame(200, $this->send($browser, $game)[0]);

        // The same as if the phone had been in a drawer for a while
        $game['entries'][0]['atMs'] = $game['startedAtMs'] = $game['startedAtMs'] - 5 * 86_400_000;
        $this->database()->executeStatement('UPDATE puzzle_chess_game SET record = jsonb_set(record, \'{entries,0,atMs}\', to_jsonb(CAST(? AS bigint))) WHERE id = ?', [$game['startedAtMs'], $game['id']]);

        self::assertSame(200, $this->send($browser, $game)[0]);
    }

    public function testAPuzzleTheyMayNotKnowStaysOut(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_WITH_STRIPE);

        $this->database()->executeStatement('UPDATE puzzle SET approved = false, hide_until = ? WHERE id = ?', [TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s'), PuzzleFixture::PUZZLE_500_01]);

        foreach ([PuzzleFixture::PUZZLE_500_01, '018d0006-0000-0000-0000-0000000000ff', 'no id'] as $puzzleId) {
            $game = PuzzleChessGameSeeding::game([PlayerFixture::PLAYER_WITH_STRIPE], [], $puzzleId);

            foreach ([1, 2] as $try) {
                self::assertSame([200, ['ok' => true, 'puzzleLeftOut' => true]], $this->send($browser, $game), $puzzleId . ', try ' . $try);
            }
        }
    }

    public function testThereIsALimitPerPlayer(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);
        $browser->disableReboot();
        $browser->getContainer()->set('limiter.puzzle_chess_save', new RateLimiterFactory(
            ['id' => 'puzzle_chess_save_test', 'policy' => 'sliding_window', 'limit' => 2, 'interval' => '1 hour'],
            new InMemoryStorage(),
        ));
        $game = PuzzleChessGameSeeding::game([PlayerFixture::PLAYER_REGULAR], []);

        self::assertSame([200, 200, 429], array_map(fn (): int => $this->send($browser, $game)[0], [1, 2, 3]));
    }

    /**
     * @return array<string, mixed>
     */
    private static function startedAt(DateTimeImmutable $startedAt): array
    {
        $atMs = PuzzleChessGameSeeding::game([], [], startedAt: $startedAt)['startedAtMs'];

        return ['startedAtMs' => $atMs, 'entries' => [['atMs' => $atMs]]];
    }

    /**
     * @param array<string, mixed> $game
     * @return array{int, mixed}
     */
    private function send(KernelBrowser $browser, array $game): array
    {
        $browser->request('POST', '/api/puzzle-chess', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($game, JSON_THROW_ON_ERROR));

        return [$browser->getResponse()->getStatusCode(), json_decode((string) $browser->getResponse()->getContent(), true)];
    }

    /**
     * @return list<list<mixed>>
     */
    private function people(string $gameId): array
    {
        return $this->database()->fetchAllNumeric('SELECT side, player_id, guest_name FROM puzzle_chess_player WHERE game_id = ? ORDER BY side, position', [$gameId]);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function browser(null|string $player, string $setting = 'everybody'): KernelBrowser
    {
        $this->overrideFeatureFlagEnvValue('PUZZLE_CHESS', $setting);
        self::ensureKernelShutdown();
        $browser = self::createClient();

        if ($player !== null) {
            TestingLogin::asPlayer($browser, $player);
        }

        return $browser;
    }
}
