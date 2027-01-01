<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Value;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Value\PuzzleChess\PuzzleChessEntry;
use SpeedPuzzling\Web\Value\PuzzleChess\PuzzleChessStanding;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The rules of puzzle chess are written twice, in assets/puzzle_chess/game.js for the phone and in PHP for the server. A list they do
 * not agree about would be a game that was played and can never be kept
 *
 * @phpstan-type Game array{limits: array{null|int, null|int}, entries: list<mixed>, standing: null|array<string, mixed>}
 */
final class PuzzleChessStandingTest extends TestCase
{
    /**
     * The same file as tests/puzzle-chess-harness.mjs reads
     */
    public function testTheSharedGames(): void
    {
        /** @var array<string, Game> $games */
        $games = json_decode((string) file_get_contents(__DIR__ . '/../puzzle-chess-games.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertGreaterThan(40, count($games));

        foreach ($games as $name => $game) {
            self::assertSame($game['standing'], self::standing($game), $name);
        }
    }

    public function testThePageAndTheServerSayTheSameAboutRandomGames(): void
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, __DIR__ . '/../puzzle-chess-random-games.mjs']);
        $process->mustRun();

        $seen = ['refused' => 0];

        foreach (explode("\n", trim($process->getOutput())) as $line) {
            /** @var Game $game */
            $game = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($game['standing'], self::standing($game), $line);

            $state = is_string($game['standing']['state'] ?? null) ? $game['standing']['state'] : 'refused';
            $seen[$state] = ($seen[$state] ?? 0) + 1;
        }

        // Of each kind enough to mean something
        foreach (['refused', 'finished', 'paused', 'running', 'out'] as $state) {
            self::assertGreaterThan(5, $seen[$state] ?? 0, $state);
        }
    }

    /**
     * @param Game $game
     *
     * @return null|array<string, mixed> in the words of game.js
     */
    private static function standing(array $game): null|array
    {
        $entries = [];

        foreach ($game['entries'] as $step => $mixed) {
            $entry = PuzzleChessEntry::fromMixed($mixed, $step);

            if ($entry === null) {
                return null;
            }

            $entries[] = $entry;
        }

        $standing = PuzzleChessStanding::after($game['limits'], $entries);

        return $standing === null ? null : [
            'state' => $standing->state->value,
            'turn' => $standing->turn,
            'used' => $standing->used,
            'pieces' => $standing->pieces,
            'out' => $standing->out,
            'alone' => $standing->alone,
            'limits' => $standing->limits,
            'winner' => $standing->isTie() ? 'tie' : $standing->winner(),
            'lastTurn' => $standing->lastTurn,
        ];
    }
}
