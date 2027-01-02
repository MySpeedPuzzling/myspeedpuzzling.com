<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Exceptions\PuzzleChessGameNotFound;
use SpeedPuzzling\Web\Query\GetPuzzleChessGames;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Results\PuzzleChess\KeptPuzzleChessGame;
use SpeedPuzzling\Web\Results\PuzzleChess\PuzzleChessPersonInGame;
use SpeedPuzzling\Web\Results\PuzzleChess\PuzzleChessScore;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleChessGameSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

final class GetPuzzleChessGamesTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testEverybodyWhoPlayedReadsItFromTheirSide(): void
    {
        $older = $this->game([PlayerFixture::PLAYER_REGULAR], [], null, TestClock::now()->modify('-2 days'));
        $newer = $this->game([PlayerFixture::PLAYER_REGULAR, ['name' => 'Ann']], [PlayerFixture::PLAYER_WITH_FAVORITES], PuzzleFixture::PUZZLE_500_01);

        $ours = $this->seenBy(PlayerFixture::PLAYER_REGULAR);
        self::assertSame([$newer, $older], array_column($ours, 'gameId'));
        self::assertSame([[PlayerFixture::PLAYER_REGULAR_NAME, 'Ann'], [PlayerFixture::PLAYER_WITH_FAVORITES_NAME]], self::names($ours[0]));
        self::assertSame([true, 0, [65, 40], 1], [$ours[0]->isKeptByReader, $ours[0]->readersSide, $ours[0]->seconds, $ours[0]->winner]);
        self::assertSame(PuzzleFixture::PUZZLE_500_01, $ours[0]->puzzle?->puzzleId);
        self::assertSame([[PlayerFixture::PLAYER_REGULAR_NAME], [null]], self::names($ours[1]));
        self::assertSame([null, false], [$ours[1]->puzzle, $ours[1]->isPuzzleSecret]);

        $theirs = $this->seenBy(PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame([$newer], array_column($theirs, 'gameId'));
        self::assertSame([false, 1], [$theirs[0]->isKeptByReader, $theirs[0]->readersSide]);

        $one = self::getContainer()->get(GetPuzzleChessGames::class)->one($newer, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertEquals($theirs[0], $one);

        // A stranger is told the same of this game and of none
        foreach ([$newer, Uuid::uuid7()->toString()] as $gameId) {
            try {
                self::getContainer()->get(GetPuzzleChessGames::class)->one($gameId, PlayerFixture::PLAYER_ADMIN);
                self::fail('A stranger read it');
            } catch (PuzzleChessGameNotFound) {
            }
        }
    }

    public function testAPrivatePlayerHasNoNameButForThemselves(): void
    {
        PuzzleChessGameSeeding::withoutTheBlockOfThePrivatePlayer($this->database);
        $this->game([PlayerFixture::PLAYER_REGULAR], [PlayerFixture::PLAYER_PRIVATE]);

        $person = $this->seenBy(PlayerFixture::PLAYER_REGULAR)[0]->sides[1][0];
        self::assertEquals(new PuzzleChessPersonInGame(name: null, playerId: null, isReader: false), $person);

        $self = $this->seenBy(PlayerFixture::PLAYER_PRIVATE)[0]->sides[1][0];
        self::assertSame([PlayerFixture::PLAYER_PRIVATE, true], [$self->playerId, $self->isReader]);
        self::assertNotNull($self->name);
    }

    public function testTheScoreIsOnlyWithSomebodyTheReaderSees(): void
    {
        PuzzleChessGameSeeding::withoutTheBlockOfThePrivatePlayer($this->database);
        $this->game([PlayerFixture::PLAYER_REGULAR], [PlayerFixture::PLAYER_PRIVATE]);
        $this->game([PlayerFixture::PLAYER_REGULAR], [PlayerFixture::PLAYER_WITH_FAVORITES]);

        $this->seenBy(PlayerFixture::PLAYER_REGULAR);
        $scores = fn (): array => array_map(static fn (PuzzleChessScore $score): array => [$score->name, $score->mine, $score->theirs], self::getContainer()->get(GetPuzzleChessGames::class)->scores(PlayerFixture::PLAYER_REGULAR));
        self::assertSame([[PlayerFixture::PLAYER_WITH_FAVORITES_NAME, 0, 1]], $scores());

        $this->database->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (?, ?, ?, ' . TestClock::SQL_NOW . ", 'self')",
            [Uuid::uuid7()->toString(), PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES],
        );
        $this->seenBy(PlayerFixture::PLAYER_REGULAR);
        self::assertSame([], $scores());
    }

    public function testABlockTakesTheNameAwayForWhoBlockedAlone(): void
    {
        $this->game([PlayerFixture::PLAYER_REGULAR], [PlayerFixture::PLAYER_WITH_FAVORITES]);
        $this->database->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (?, ?, ?, ' . TestClock::SQL_NOW . ", 'self')",
            [Uuid::uuid7()->toString(), PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES],
        );

        $game = $this->seenBy(PlayerFixture::PLAYER_REGULAR)[0];
        self::assertSame([[PlayerFixture::PLAYER_REGULAR_NAME], [null]], self::names($game));
        self::assertNull($game->sides[1][0]->playerId);
        self::assertSame([[PlayerFixture::PLAYER_REGULAR_NAME], [PlayerFixture::PLAYER_WITH_FAVORITES_NAME]], self::names($this->seenBy(PlayerFixture::PLAYER_WITH_FAVORITES)[0]));
    }

    /**
     * Kept before the puzzle became an event's secret
     */
    public function testAGameStaysWhenItsPuzzleIsDeleted(): void
    {
        $puzzleId = Uuid::uuid7()->toString();
        // A puzzle nothing else belongs to: a copy of another one
        $this->database->executeStatement(
            "INSERT INTO puzzle SELECT (jsonb_populate_record(puzzle, jsonb_build_object('id', ?::text, 'name', 'Short-lived', 'ean', NULL, 'identification_number', NULL))).* FROM puzzle WHERE id = ?",
            [$puzzleId, PuzzleFixture::PUZZLE_500_01],
        );
        $this->game([PlayerFixture::PLAYER_REGULAR], [], $puzzleId);
        self::assertSame('Short-lived', $this->seenBy(PlayerFixture::PLAYER_REGULAR)[0]->puzzle?->name);

        $this->database->executeStatement('DELETE FROM puzzle WHERE id = ?', [$puzzleId]);
        $game = $this->seenBy(PlayerFixture::PLAYER_REGULAR)[0];
        // Nobody is told of a secret: there is none
        self::assertSame([null, false], [$game->puzzle, $game->isPuzzleSecret]);
    }

    public function testASecretPuzzleIsNotNamed(): void
    {
        $this->game([PlayerFixture::PLAYER_REGULAR], [PlayerFixture::PLAYER_ADMIN], PuzzleFixture::PUZZLE_500_01);
        $later = TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s');

        $this->database->executeStatement('UPDATE puzzle SET hide_image_until = ? WHERE id = ?', [$later, PuzzleFixture::PUZZLE_500_01]);
        $game = $this->seenBy(PlayerFixture::PLAYER_REGULAR)[0];
        self::assertNotNull($game->puzzle);
        self::assertNull($game->puzzle->image);

        $this->database->executeStatement('UPDATE puzzle SET hide_until = ?, approved = false WHERE id = ?', [$later, PuzzleFixture::PUZZLE_500_01]);
        $game = $this->seenBy(PlayerFixture::PLAYER_REGULAR)[0];
        self::assertSame([null, true], [$game->puzzle, $game->isPuzzleSecret]);
        // An admin knows it, and played the same game
        $game = $this->seenBy(PlayerFixture::PLAYER_ADMIN)[0];
        self::assertSame([PuzzleFixture::PUZZLE_500_01, false], [$game->puzzle?->puzzleId, $game->isPuzzleSecret]);
    }

    /**
     * @param list<string|array{playerId?: null|string, name?: string}> $blue
     * @param list<string|array{playerId?: null|string, name?: string}> $amber
     */
    private function game(array $blue, array $amber, null|string $puzzleId = null, null|DateTimeImmutable $startedAt = null): string
    {
        return PuzzleChessGameSeeding::kept($this->messageBus, PlayerFixture::PLAYER_REGULAR_USER_ID, $blue, $amber, $puzzleId, $startedAt);
    }

    /**
     * @return list<list<null|string>>
     */
    private static function names(KeptPuzzleChessGame $game): array
    {
        return array_map(static fn (array $people): array => array_map(static fn (PuzzleChessPersonInGame $person): null|string => $person->name, $people), $game->sides);
    }

    /**
     * @return list<KeptPuzzleChessGame>
     */
    private function seenBy(string $playerId): array
    {
        $container = self::getContainer();
        $player = $container->get(PlayerRepository::class)->get($playerId);
        assert($player->userId !== null);
        $account = $container->get(UserAccountRepository::class)->findByUserId($player->userId)
            ?? new UserAccount(Uuid::uuid7(), $player->userId, $player->code . '@test.local', TestClock::now());
        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($account, 'main', $account->getRoles()));

        $container->get(RetrieveLoggedUserProfile::class)->reset();
        $container->get(HiddenPlayers::class)->reset();
        $container->get(PrivateProfileAccess::class)->reset();

        return $container->get(GetPuzzleChessGames::class)->ofPlayer($playerId);
    }
}
