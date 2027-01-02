<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\SavePuzzleChessGame;
use SpeedPuzzling\Web\Tests\DataFixtures\UserBlockFixture;
use SpeedPuzzling\Web\Value\PuzzleChess\FinishedPuzzleChessGame;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A finished game of puzzle chess as the page sends it: blue 1:05, amber 0:40, so amber wins
 */
final class PuzzleChessGameSeeding
{
    /**
     * @param list<string|array{playerId?: null|string, name?: string}> $blue a text is a player's id
     * @param list<string|array{playerId?: null|string, name?: string}> $amber
     * @return array{v: int, id: string, puzzleId: null|string, startedAtMs: int, sides: list<array{people: list<array{playerId?: null|string, name?: string}>, limitMs: null|int}>, entries: list<array<string, null|int|string>>}
     */
    public static function game(array $blue, array $amber, null|string $puzzleId = null, null|DateTimeImmutable $startedAt = null, null|string $id = null): array
    {
        $start = (int) ($startedAt ?? TestClock::now()->modify('-10 minutes'))->format('Uv');
        $people = static fn (array $side): array => array_map(static fn (string|array $person): array => is_string($person) ? ['playerId' => $person, 'name' => 'On the phone'] : $person, $side);

        return [
            'v' => 1,
            'id' => $id ?? Uuid::uuid7()->toString(),
            'puzzleId' => $puzzleId,
            'startedAtMs' => $start,
            'sides' => [
                ['people' => $people($blue), 'limitMs' => null],
                ['people' => $people($amber), 'limitMs' => null],
            ],
            'entries' => [
                ['step' => 0, 'by' => null, 'atMs' => $start, 'type' => 'start', 'side' => 0],
                ['step' => 1, 'by' => null, 'atMs' => $start + 65_000, 'type' => 'turn', 'side' => 0, 'tookMs' => 65_000],
                ['step' => 2, 'by' => null, 'atMs' => $start + 105_000, 'type' => 'pause', 'tookMs' => 40_000],
                ['step' => 3, 'by' => null, 'atMs' => $start + 110_000, 'type' => 'finish'],
            ],
        ];
    }

    /**
     * The fixtures have a block between the regular and the private player, and a block makes a typed name out of an account
     */
    public static function withoutTheBlockOfThePrivatePlayer(Connection $database): void
    {
        $database->executeStatement('DELETE FROM user_block WHERE id = ?', [UserBlockFixture::BLOCK_REGULAR_BLOCKS_PRIVATE]);
    }

    /**
     * @param list<string|array{playerId?: null|string, name?: string}> $blue
     * @param list<string|array{playerId?: null|string, name?: string}> $amber
     * @return string the game's id
     */
    public static function kept(MessageBusInterface $messageBus, string $userId, array $blue, array $amber, null|string $puzzleId = null, null|DateTimeImmutable $startedAt = null): string
    {
        $game = self::game($blue, $amber, $puzzleId, $startedAt);
        $messageBus->dispatch(new SavePuzzleChessGame($userId, FinishedPuzzleChessGame::fromJson(json_encode($game, JSON_THROW_ON_ERROR))));

        return $game['id'];
    }
}
