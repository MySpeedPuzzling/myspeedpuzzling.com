<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\PuzzleChessGameCannotBeSolved;
use SpeedPuzzling\Web\Exceptions\PuzzleChessGameNotFound;
use SpeedPuzzling\Web\Message\AddChessPuzzleToSolved;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DeletePuzzleChessGame;
use SpeedPuzzling\Web\Message\DeletePuzzleSolvingTime;
use SpeedPuzzling\Web\Message\LeavePuzzleChessGame;
use SpeedPuzzling\Web\Message\RevertPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleChessGameSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\NotificationType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What happens to a kept game of puzzle chess (docs/features/puzzle-chess.md "The saved game")
 */
final class PuzzleChessGameHandlersTest extends KernelTestCase
{
    private const string US = PlayerFixture::PLAYER_REGULAR_USER_ID;
    private const string THEM = PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID;

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testWhoeverKeptItDeletesItForEverybody(): void
    {
        $gameId = $this->ourGame();

        // Somebody who played it only leaves it, a stranger has no such game
        foreach ([self::THEM, PlayerFixture::PLAYER_PRIVATE_USER_ID] as $userId) {
            $this->assertRefused(PuzzleChessGameNotFound::class, new DeletePuzzleChessGame(Uuid::fromString($gameId), $userId));
        }

        $this->dispatch(new DeletePuzzleChessGame(Uuid::fromString($gameId), self::US));
        self::assertSame([0, 0], [$this->rowsIn('puzzle_chess_game'), $this->rowsIn('puzzle_chess_player')]);
        $this->assertRefused(PuzzleChessGameNotFound::class, new DeletePuzzleChessGame(Uuid::fromString($gameId), self::US));
    }

    public function testWhoLeavesStaysWithTheirNameForTheOthers(): void
    {
        $gameId = $this->ourGame();

        // Gone from it, the one who kept it could not delete it any more
        foreach ([self::US, PlayerFixture::PLAYER_PRIVATE_USER_ID] as $userId) {
            $this->assertRefused(PuzzleChessGameNotFound::class, new LeavePuzzleChessGame(Uuid::fromString($gameId), $userId));
        }

        $this->dispatch(new LeavePuzzleChessGame(Uuid::fromString($gameId), self::THEM));
        self::assertSame([[PlayerFixture::PLAYER_REGULAR, null], [null, PlayerFixture::PLAYER_WITH_FAVORITES_NAME]], $this->people($gameId));
        $this->assertRefused(PuzzleChessGameNotFound::class, new LeavePuzzleChessGame(Uuid::fromString($gameId), self::THEM));
    }

    public function testAPrivatePlayerLeavesWithoutAName(): void
    {
        PuzzleChessGameSeeding::withoutTheBlockOfThePrivatePlayer($this->database);
        $gameId = PuzzleChessGameSeeding::kept($this->messageBus, self::US, [PlayerFixture::PLAYER_REGULAR], [PlayerFixture::PLAYER_PRIVATE]);

        $this->dispatch(new LeavePuzzleChessGame(Uuid::fromString($gameId), PlayerFixture::PLAYER_PRIVATE_USER_ID));
        self::assertSame([[PlayerFixture::PLAYER_REGULAR, null], [null, null]], $this->people($gameId));
    }

    public function testADeletedAccountLeavesItsGames(): void
    {
        $withThem = $this->ourGame(PuzzleFixture::PUZZLE_500_01);
        $alone = PuzzleChessGameSeeding::kept($this->messageBus, self::US, [PlayerFixture::PLAYER_REGULAR], [['name' => 'Ann']]);
        $theirs = PuzzleChessGameSeeding::kept($this->messageBus, self::THEM, [PlayerFixture::PLAYER_WITH_FAVORITES], [PlayerFixture::PLAYER_REGULAR]);
        // Their own result, made of a game the others keep: it goes with them
        $this->dispatch(new AddChessPuzzleToSolved(Uuid::fromString($withThem), self::US));
        self::assertNotNull($this->solvedTime($withThem));

        $this->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));

        self::assertSame([[null, PlayerFixture::PLAYER_REGULAR_NAME], [PlayerFixture::PLAYER_WITH_FAVORITES, null]], $this->people($withThem));
        self::assertSame([[PlayerFixture::PLAYER_WITH_FAVORITES, null], [null, PlayerFixture::PLAYER_REGULAR_NAME]], $this->people($theirs));
        self::assertFalse($this->database->fetchOne('SELECT 1 FROM puzzle_chess_game WHERE id = ?', [$alone]), 'Nobody is left who could open it');
        self::assertSame([null, PlayerFixture::PLAYER_WITH_FAVORITES], $this->database->fetchFirstColumn('SELECT saved_by_id FROM puzzle_chess_game WHERE id IN (?, ?) ORDER BY saved_by_id NULLS FIRST', [$withThem, $theirs]));
    }

    public function testThePuzzleIsAddedToOurSolvedOnesOnce(): void
    {
        $gameId = PuzzleChessGameSeeding::kept(
            $this->messageBus,
            self::US,
            [PlayerFixture::PLAYER_REGULAR, ['name' => 'Anna, Petr']],
            // Typed like somebody's code: never their account
            [PlayerFixture::PLAYER_WITH_FAVORITES, ['name' => '#admin'], ['name' => '# ,'], ['name' => '']],
            PuzzleFixture::PUZZLE_500_01,
            TestClock::now()->modify('-3 days'),
        );

        // Two of them tap
        $this->dispatch(new AddChessPuzzleToSolved(Uuid::fromString($gameId), self::THEM));
        $timeId = $this->solvedTime($gameId);
        $this->dispatch(new AddChessPuzzleToSolved(Uuid::fromString($gameId), self::US));
        self::assertNotNull($timeId);
        self::assertSame($timeId, $this->solvedTime($gameId));

        $result = $this->database->fetchAssociative('SELECT player_id, puzzle_id, seconds_to_solve, first_attempt, finished_at::date::text AS day, team FROM puzzle_solving_time WHERE id = ?', [$timeId]);
        self::assertIsArray($result);
        $team = $result['team'];
        unset($result['team']);
        self::assertSame([
            'player_id' => PlayerFixture::PLAYER_WITH_FAVORITES,
            'puzzle_id' => PuzzleFixture::PUZZLE_500_01,
            'seconds_to_solve' => null,
            'first_attempt' => false,
            'day' => TestClock::now()->modify('-3 days')->format('Y-m-d'),
        ], $result);
        self::assertIsString($team);
        /** @var array{puzzlers: list<array{player_id: null|string, player_name: null|string}>} $decoded */
        $decoded = json_decode($team, true, flags: JSON_THROW_ON_ERROR);
        $accounts = array_filter(array_column($decoded['puzzlers'], 'player_id'));
        self::assertEqualsCanonicalizing([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES], $accounts);
        $guests = array_filter($decoded['puzzlers'], static fn (array $puzzler): bool => $puzzler['player_id'] === null);
        self::assertEqualsCanonicalizing(['Anna Petr', 'admin'], array_column($guests, 'player_name'));

        // Deleted, it can be added again
        $this->dispatch(new DeletePuzzleSolvingTime(self::THEM, $timeId));
        self::assertNull($this->solvedTime($gameId));
        $this->dispatch(new AddChessPuzzleToSolved(Uuid::fromString($gameId), self::US));
        self::assertNotNull($this->solvedTime($gameId));
    }

    /**
     * The usual bell row for who was written down, as with any result of two
     */
    public function testTheOtherOneHearsOfTheSolvedPuzzle(): void
    {
        $gameId = $this->ourGame(PuzzleFixture::PUZZLE_500_01);
        $this->dispatch(new AddChessPuzzleToSolved(Uuid::fromString($gameId), self::US));

        self::assertSame(
            [PlayerFixture::PLAYER_WITH_FAVORITES],
            $this->database->fetchFirstColumn("SELECT player_id FROM notification WHERE target_solving_time_id = ? AND type = 'TimeAddedWithYou'", [$this->solvedTime($gameId)]),
        );
    }

    /**
     * Nothing comes to the account of somebody with a block, whoever blocked whom, and nobody is told why
     */
    #[DataProvider('provideBlocks')]
    public function testABlockKeepsTheAccountOut(string $blocker, string $blocked): void
    {
        $before = $this->ourGame(PuzzleFixture::PUZZLE_500_01);
        $this->database->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (?, ?, ?, ' . TestClock::SQL_NOW . ", 'self')",
            [Uuid::uuid7()->toString(), $blocker, $blocked],
        );

        // Blocked since the game: a guest in the result
        $this->dispatch(new AddChessPuzzleToSolved(Uuid::fromString($before), self::US));
        $timeId = $this->solvedTime($before);
        self::assertNotNull($timeId);
        $team = $this->database->fetchOne('SELECT team FROM puzzle_solving_time WHERE id = ?', [$timeId]);
        self::assertIsString($team);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_FAVORITES, $team);
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $team);
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM notification WHERE target_solving_time_id = ? AND type = ?', [$timeId, NotificationType::TimeAddedWithYou->value]));

        // Blocked before it was saved: a name in the game
        self::assertSame([[PlayerFixture::PLAYER_REGULAR, null], [null, 'On the phone']], $this->people($this->ourGame()));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideBlocks(): iterable
    {
        yield 'they blocked who saves' => [PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_REGULAR];
        yield 'who saves blocked them' => [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES];
    }

    /**
     * @param Closure(self): string $game
     * @param class-string<\Throwable> $expected
     */
    #[DataProvider('provideGamesThatCannotBeSolved')]
    public function testThereIsNothingToAdd(Closure $game, string $userId, string $expected): void
    {
        $solvedBefore = $this->rowsIn('puzzle_solving_time');

        $this->assertRefused($expected, new AddChessPuzzleToSolved(Uuid::fromString($game($this)), $userId));
        self::assertSame($solvedBefore, $this->rowsIn('puzzle_solving_time'));
    }

    /**
     * @return iterable<string, array{Closure(self): string, string, class-string<\Throwable>}>
     */
    public static function provideGamesThatCannotBeSolved(): iterable
    {
        yield 'nobody said which puzzle' => [static fn (self $test): string => $test->ourGame(), self::US, PuzzleChessGameCannotBeSolved::class];
        yield 'nobody else can be written down' => [
            static fn (self $test): string => PuzzleChessGameSeeding::kept($test->messageBus, self::US, [PlayerFixture::PLAYER_REGULAR], [], PuzzleFixture::PUZZLE_500_01),
            self::US,
            PuzzleChessGameCannotBeSolved::class,
        ];
        yield 'the puzzle became a secret' => [
            static function (self $test): string {
                $gameId = $test->ourGame(PuzzleFixture::PUZZLE_500_01);
                $test->database->executeStatement('UPDATE puzzle SET approved = false, hide_until = ? WHERE id = ?', [TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s'), PuzzleFixture::PUZZLE_500_01]);

                return $gameId;
            },
            self::US,
            PuzzleChessGameCannotBeSolved::class,
        ];
        yield 'a stranger' => [static fn (self $test): string => $test->ourGame(PuzzleFixture::PUZZLE_500_01), PlayerFixture::PLAYER_PRIVATE_USER_ID, PuzzleChessGameNotFound::class];
    }

    public function testAMergeMovesTheGameToTheOtherPuzzleAndTheRevertBack(): void
    {
        $moved = $this->ourGame(PuzzleFixture::PUZZLE_500_05);
        $there = $this->ourGame(PuzzleFixture::PUZZLE_500_04);
        $mergeRequestId = Uuid::uuid7()->toString();

        $this->dispatch(new SubmitPuzzleMergeRequest($mergeRequestId, PuzzleFixture::PUZZLE_500_04, PlayerFixture::PLAYER_REGULAR, [PuzzleFixture::PUZZLE_500_05]));
        $this->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
            mergedName: 'Merged',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 500,
            mergedManufacturerId: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            selectedImagePuzzleId: null,
        ));
        self::assertSame([PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_04], [$this->puzzle($moved), $this->puzzle($there)]);

        $this->dispatch(new RevertPuzzleMergeRequest(mergeRequestId: $mergeRequestId, adminId: PlayerFixture::PLAYER_ADMIN, survivorPuzzleId: PuzzleFixture::PUZZLE_500_04));
        self::assertSame([PuzzleFixture::PUZZLE_500_05, PuzzleFixture::PUZZLE_500_04], [$this->puzzle($moved), $this->puzzle($there)]);
    }

    private function ourGame(null|string $puzzleId = null): string
    {
        return PuzzleChessGameSeeding::kept($this->messageBus, self::US, [PlayerFixture::PLAYER_REGULAR], [PlayerFixture::PLAYER_WITH_FAVORITES], $puzzleId);
    }

    private function dispatch(object $message): void
    {
        // Every tap is a request of its own
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch($message);
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    private function assertRefused(string $expected, object $message): void
    {
        try {
            $this->dispatch($message);
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf($expected, $exception->getPrevious());

            return;
        } catch (\Throwable $exception) {
            // One with a status of its own arrives unwrapped
            self::assertInstanceOf($expected, $exception);

            return;
        }

        self::fail('It was not refused');
    }

    /**
     * @return list<list<mixed>>
     */
    private function people(string $gameId): array
    {
        return $this->database->fetchAllNumeric('SELECT player_id, guest_name FROM puzzle_chess_player WHERE game_id = ? ORDER BY side, position', [$gameId]);
    }

    private function solvedTime(string $gameId): null|string
    {
        $timeId = $this->database->fetchOne('SELECT solved_time_id FROM puzzle_chess_game WHERE id = ?', [$gameId]);

        return is_string($timeId) ? $timeId : null;
    }

    private function puzzle(string $gameId): mixed
    {
        return $this->database->fetchOne('SELECT puzzle_id FROM puzzle_chess_game WHERE id = ?', [$gameId]);
    }

    private function rowsIn(string $table): mixed
    {
        return $this->database->fetchOne("SELECT COUNT(*) FROM {$table}");
    }
}
