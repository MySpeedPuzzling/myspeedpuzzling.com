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
use SpeedPuzzling\Web\Results\PuzzleChess\PuzzleChessScore;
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
    public const int PAGE = 20;
    // More people than anybody plays against, so that the page cannot grow without an end
    private const int SCORES_AT_MOST = 50;

    public function __construct(
        private Connection $database,
        private HiddenPlayers $hiddenPlayers,
        private PrivateProfileAccess $privateProfileAccess,
        private SecretPuzzleAccess $secretPuzzleAccess,
        private ClockInterface $clock,
    ) {
    }

    /**
     * All of them, for the player's own download. A page takes page()
     *
     * @return list<KeptPuzzleChessGame> the newest first
     */
    public function ofPlayer(string $playerId): array
    {
        return $this->read($playerId);
    }

    /**
     * @return list<KeptPuzzleChessGame> the newest first, PAGE of them and one more that says there are more
     */
    public function page(string $playerId, int $offset): array
    {
        return $this->read($playerId, limit: self::PAGE + 1, offset: $offset);
    }

    public function hasAny(string $playerId): bool
    {
        return $this->database->fetchOne('SELECT 1 FROM puzzle_chess_player WHERE player_id = :playerId LIMIT 1', ['playerId' => $playerId]) !== false;
    }

    /**
     * Over all their games one against one
     *
     * @return list<PuzzleChessScore> whoever they played last is first
     */
    public function scores(string $playerId): array
    {
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('player');

        /** @var list<array{name: null|string, code: string, mine: int, theirs: int}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT
    player.name,
    player.code,
    COUNT(*) FILTER (WHERE game.winner = mine.side) AS mine,
    COUNT(*) FILTER (WHERE game.winner = other.side) AS theirs
FROM puzzle_chess_player mine
INNER JOIN puzzle_chess_game game ON game.id = mine.game_id
INNER JOIN puzzle_chess_player other ON other.game_id = mine.game_id AND other.side <> mine.side
INNER JOIN player ON player.id = other.player_id
WHERE mine.player_id = :playerId
    AND NOT COALESCE({$isPrivate}, false)
    {$this->hiddenPlayers->sqlExclude('other.player_id')}
    AND NOT EXISTS (SELECT 1 FROM puzzle_chess_player third WHERE third.game_id = mine.game_id AND third.id NOT IN (mine.id, other.id))
GROUP BY player.id
ORDER BY MAX(game.started_at) DESC, player.id
LIMIT :limit
SQL,
            ['playerId' => $playerId, 'limit' => self::SCORES_AT_MOST],
        );

        return array_map(static fn (array $row): PuzzleChessScore => new PuzzleChessScore(PlayerDisplayName::of($row['name'], $row['code']), $row['mine'], $row['theirs']), $rows);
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
    private function read(string $playerId, null|string $gameId = null, null|int $limit = null, int $offset = 0): array
    {
        $isPrivate = $this->privateProfileAccess->sqlIsPrivate('player');
        $oneGame = $gameId === null ? '' : 'AND puzzle_chess_game.id = :gameId';
        $onePage = $limit === null ? '' : 'LIMIT :limit OFFSET :offset';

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
    EXISTS (
        SELECT 1
        FROM puzzle_solving_time solved
        WHERE solved.id = game.solved_time_id
            AND (solved.player_id = person.player_id OR (solved.team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', person.player_id)))
    ) AS is_in_solved,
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
FROM (
    SELECT puzzle_chess_player.game_id, puzzle_chess_player.side
    FROM puzzle_chess_player
    INNER JOIN puzzle_chess_game ON puzzle_chess_game.id = puzzle_chess_player.game_id
    WHERE puzzle_chess_player.player_id = :playerId {$oneGame}
    ORDER BY puzzle_chess_game.started_at DESC, puzzle_chess_game.id DESC
    {$onePage}
) mine
INNER JOIN puzzle_chess_game game ON game.id = mine.game_id
INNER JOIN puzzle_chess_player person ON person.game_id = game.id
LEFT JOIN player ON player.id = person.player_id
LEFT JOIN puzzle ON puzzle.id = game.puzzle_id
LEFT JOIN manufacturer ON manufacturer.id = puzzle.manufacturer_id
ORDER BY game.started_at DESC, game.id DESC, person.side, person.position
SQL,
            ['playerId' => $playerId, 'now' => $this->clock->now()->format('Y-m-d H:i:s'), ...($gameId === null ? [] : ['gameId' => $gameId]), ...($limit === null ? [] : ['limit' => $limit, 'offset' => $offset])],
        );

        /** @var list<array{game_id: string, started_at: string, ended_at: string, winner: null|int, used_ms_0: int, used_ms_1: int, solved_time_id: null|string, was_time_up: bool, is_kept_by_reader: bool, readers_side: int, side: int, is_in_solved: bool, guest_name: null|string, player_id: null|string, player_name: null|string, player_code: null|string, is_private: bool, puzzle_id: null|string, puzzle_name: null|string, pieces_count: null|int, puzzle_image: null|string, brand_name: null|string}> $rows */
        $secret = $this->secretPuzzleAccess->hiddenFromPlayerAmong(array_values(array_unique(array_filter(array_column($rows, 'puzzle_id')))), $playerId);
        $games = [];
        $people = [];
        $canBeSolved = [];
        $isInSolvedOfAll = [];

        foreach ($rows as $row) {
            $games[$row['game_id']] = $row;
            // As AddChessPuzzleToSolvedHandler writes them down
            $canBeSolved[$row['game_id']] = ($canBeSolved[$row['game_id']] ?? false) || ($row['player_id'] !== null && $row['player_id'] !== strtolower($playerId)) || ($row['player_id'] === null && preg_match('/[^\s,#]/u', (string) $row['guest_name']) === 1);
            $isInSolvedOfAll[$row['game_id']] = ($isInSolvedOfAll[$row['game_id']] ?? true) && ($row['player_id'] === null || $row['is_in_solved']);
            $people[$row['game_id']][$row['side']][] = $this->person($row['player_id'], $row['player_name'], $row['player_code'], $row['guest_name'], $row['is_private'], $playerId);
        }

        return array_map(static function (array $game) use ($people, $secret, $canBeSolved, $isInSolvedOfAll): KeptPuzzleChessGame {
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
                isInSolvedOfAll: $isInSolvedOfAll[$game['game_id']],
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
