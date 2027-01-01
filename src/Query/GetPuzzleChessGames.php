<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use LogicException;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PuzzleChessGameNotFound;
use SpeedPuzzling\Web\Results\PuzzleChess\KeptPuzzleChessGame;
use SpeedPuzzling\Web\Results\PuzzleChess\PuzzleChessPersonInGame;
use SpeedPuzzling\Web\Results\PuzzleChess\PuzzleChessPuzzle;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Value\PlayerDisplayName;
use SpeedPuzzling\Web\Value\PuzzleChess\PuzzleChessStanding;

/**
 * The games of puzzle chess somebody played, for themselves alone: the reader is always the signed-in player. They are read nowhere else
 * (PuzzleChessReadersCoverageTest). Somebody the reader blocked and a private player stay in the game without their name, and without
 * anything that says who they are
 */
readonly final class GetPuzzleChessGames
{
    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<KeptPuzzleChessGame> the newest first
     */
    public function ofPlayer(string $playerId): array
    {
        return $this->read($playerId);
    }

    /**
     * @throws PuzzleChessGameNotFound when they did not play it, too
     */
    public function one(string $gameId, string $playerId): KeptPuzzleChessGame
    {
        return $this->read($playerId, $gameId)[0] ?? throw new PuzzleChessGameNotFound();
    }

    /**
     * @return list<KeptPuzzleChessGame>
     */
    private function read(string $playerId, null|string $gameId = null): array
    {
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('player');
        $oneGame = $gameId === null ? '' : 'AND game.id = :gameId';

        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    game.id AS game_id,
    game.started_at,
    game.ended_at,
    game.winner,
    game.used_ms_0,
    game.used_ms_1,
    game.solved_time_id,
    jsonb_path_exists(game.record, '$.entries[*] ? (@.type == "out")') AS was_time_up,
    COALESCE(game.saved_by_id = :playerId, false) AS is_kept_by_reader,
    mine.side AS readers_side,
    person.side,
    person.guest_name,
    player.id AS player_id,
    player.name AS player_name,
    player.code AS player_code,
    COALESCE({$isPrivate}, false) AS is_private,
    puzzle.id AS puzzle_id,
    puzzle.name AS puzzle_name,
    puzzle.pieces_count,
    CASE WHEN puzzle.hide_image_until > :now THEN NULL ELSE puzzle.image END AS puzzle_image,
    manufacturer.name AS brand_name
FROM puzzle_chess_player mine
INNER JOIN puzzle_chess_game game ON game.id = mine.game_id
INNER JOIN puzzle_chess_player person ON person.game_id = game.id
LEFT JOIN player ON player.id = person.player_id
LEFT JOIN puzzle ON puzzle.id = game.puzzle_id
LEFT JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
WHERE mine.player_id = :playerId {$oneGame}
ORDER BY game.started_at DESC, game.id DESC, person.side, person.position
SQL,
            ['playerId' => $playerId, 'now' => $this->clock->now()->format('Y-m-d H:i:s'), ...($gameId === null ? [] : ['gameId' => $gameId])],
        );

        /** @var list<array{game_id: string, started_at: string, ended_at: string, winner: null|int, used_ms_0: int, used_ms_1: int, solved_time_id: null|string, was_time_up: bool, is_kept_by_reader: bool, readers_side: int, side: int, guest_name: null|string, player_id: null|string, player_name: null|string, player_code: null|string, is_private: bool, puzzle_id: null|string, puzzle_name: null|string, pieces_count: null|int, puzzle_image: null|string, brand_name: null|string}> $rows */
        $secret = $this->secretPuzzleAccess->hiddenFromPlayerAmong(array_values(array_unique(array_filter(array_column($rows, 'puzzle_id')))), $playerId);
        $games = [];
        $people = [];
        $canBeSolved = [];

        foreach ($rows as $row) {
            $games[$row['game_id']] = $row;
            // As AddChessPuzzleToSolvedHandler writes them down
            $canBeSolved[$row['game_id']] = ($canBeSolved[$row['game_id']] ?? false) || ($row['player_id'] !== null && $row['player_id'] !== strtolower($playerId)) || ($row['player_id'] === null && preg_match('/[^\s,#]/u', (string) $row['guest_name']) === 1);
            $people[$row['game_id']][$row['side']][] = $this->person($row['player_id'], $row['player_name'], $row['player_code'], $row['guest_name'], $row['is_private'], $playerId);
        }

        return array_map(static function (array $game) use ($people, $secret, $canBeSolved): KeptPuzzleChessGame {
            $isSecret = $game['puzzle_id'] !== null && isset($secret[strtolower($game['puzzle_id'])]);

            return new KeptPuzzleChessGame(
                gameId: $game['game_id'],
                startedAt: new DateTimeImmutable($game['started_at']),
                endedAt: new DateTimeImmutable($game['ended_at']),
                sides: [
                    $people[$game['game_id']][0] ?? throw new LogicException('A kept game of puzzle chess has nobody on the blue side.'),
                    $people[$game['game_id']][1] ?? throw new LogicException('A kept game of puzzle chess has nobody on the amber side.'),
                ],
                seconds: [PuzzleChessStanding::seconds($game['used_ms_0']), PuzzleChessStanding::seconds($game['used_ms_1'])],
                winner: $game['winner'],
                readersSide: $game['readers_side'],
                isKeptByReader: $game['is_kept_by_reader'],
                puzzle: $game['puzzle_id'] === null || $isSecret ? null : new PuzzleChessPuzzle(
                    puzzleId: $game['puzzle_id'],
                    name: (string) $game['puzzle_name'],
                    brandName: $game['brand_name'],
                    piecesCount: (int) $game['pieces_count'],
                    image: $game['puzzle_image'],
                ),
                isPuzzleSecret: $isSecret,
                solvedTimeId: $game['solved_time_id'],
                wasTimeUp: $game['was_time_up'],
                canBeSolved: $canBeSolved[$game['game_id']],
            );
        }, array_values($games));
    }

    private function person(null|string $playerId, null|string $name, null|string $code, null|string $guestName, bool $isPrivate, string $readerId): PuzzleChessPersonInGame
    {
        if ($playerId === null || $code === null) {
            return new PuzzleChessPersonInGame(name: $guestName, playerId: null, isReader: false);
        }

        $isReader = strtolower($playerId) === strtolower($readerId);

        if ($isReader === false && ($isPrivate || $this->hiddenPlayers->isHidden($playerId))) {
            return new PuzzleChessPersonInGame(name: null, playerId: null, isReader: false);
        }

        return new PuzzleChessPersonInGame(name: PlayerDisplayName::of($name, $code), playerId: $playerId, isReader: $isReader);
    }
}
