<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use PHPUnit\Framework\TestCase;

/**
 * A game of puzzle chess is for the people who played it: nothing of it is in the feed, a profile, statistics, records, the rating, a
 * recap, an e-mail, the search or an API (docs/features/puzzle-chess.md "The saved game"). So both tables have few readers, and each
 * says why it may
 */
final class PuzzleChessReadersCoverageTest extends TestCase
{
    private const array MAY_READ_THE_TABLES = [
        'Query/GetPlacesOfName.php' => 'a typed name somebody asked us to delete, for the internal API',
        'Query/GetPuzzleChessGames.php' => 'the people who played, each their own games',
        'Query/JustAddedPuzzle.php' => 'whether a puzzle added a moment ago is used anywhere, a yes or no',
    ];

    private const array MAY_LOAD_THE_ENTITIES = [
        'MessageHandler/RevertPuzzleMergeRequestHandler.php' => 'moves the games of a merged puzzle back',
        'Repository/PuzzleChessGameRepository.php' => 'everything else',
    ];

    public function testTheTablesAreReadHereAlone(): void
    {
        self::assertSame(array_keys(self::MAY_READ_THE_TABLES), self::filesWith('/\bpuzzle_chess_(?:game|player)\b/'));
    }

    public function testTheEntitiesAreLoadedHereAlone(): void
    {
        self::assertSame(array_keys(self::MAY_LOAD_THE_ENTITIES), self::filesWith('/\bPuzzleChess(?:Game|Player)::class\b/'));
    }

    public function testWhoAsksForAPlayersGames(): void
    {
        self::assertSame([
            'Controller/ExportPuzzlerDataDownloadController.php',
            'Controller/ExportPuzzlerDataPageController.php',
            'Controller/PuzzleChess/ChooseChessPuzzleController.php',
            'Controller/PuzzleChess/PuzzleChessGameController.php',
            'Controller/PuzzleChess/PuzzleChessGamesController.php',
        ], self::filesWith('/\bGetPuzzleChessGames \$/'));
    }

    /**
     * @return list<string> paths relative to src
     */
    private static function filesWith(string $pattern): array
    {
        $root = (string) realpath(__DIR__ . '/../src');
        $files = [];

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php' && preg_match($pattern, (string) file_get_contents($file->getPathname())) === 1) {
                $files[] = substr($file->getPathname(), strlen($root) + 1);
            }
        }

        sort($files);

        return $files;
    }
}
