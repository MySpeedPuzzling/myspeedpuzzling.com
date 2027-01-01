<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\DataImport;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\Export\ExportablePuzzleChessGame;
use SpeedPuzzling\Web\Results\PuzzleChess\KeptPuzzleChessGame;
use SpeedPuzzling\Web\Results\PuzzleChess\PuzzleChessPersonInGame;
use SpeedPuzzling\Web\Results\PuzzleChess\PuzzleChessPuzzle;
use SpeedPuzzling\Web\Services\PuzzlerDataExporter;
use SpeedPuzzling\Web\Tests\Services\DataImport\ImportTestKit as Kit;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\DataImport\ColumnCertainty;
use SpeedPuzzling\Web\Value\DataImport\KnownExportLayout;
use SpeedPuzzling\Web\Value\DataImportSheetKind;
use SpeedPuzzling\Web\Value\ExportFormat;
use SpeedPuzzling\Web\Value\Spreadsheet\SpreadsheetFormat;

/**
 * Our own export comes back into the import with the games of puzzle chess on a sheet of their own. A half's time there is
 * nobody's solving time, so the sheet is left out without a question (docs/features/puzzle-chess.md)
 */
final class OwnExportPuzzleChessTest extends TestCase
{
    public function testGamesOfPuzzleChessAreNotOfferedAsResults(): void
    {
        $content = (new PuzzlerDataExporter())->export([], ExportFormat::Xlsx, null, [new ExportablePuzzleChessGame(self::game(0)), new ExportablePuzzleChessGame(self::game(1))]);
        $sheet = (new SpreadsheetFile())->read($content, SpreadsheetFormat::Xlsx, 1);
        self::assertSame(ExportablePuzzleChessGame::ELEMENT, $sheet->title);
        self::assertCount(3, $sheet->rows);

        $mapping = (new Kit())->analyser->analyse($sheet)->mapping;
        self::assertSame([DataImportSheetKind::NotPuzzles, []], [$mapping->kind, $mapping->questions]);
        self::assertFalse($mapping->isImported());
        self::assertSame(KnownExportLayout::MYSPEEDPUZZLING_PUZZLE_CHESS, $mapping->layout);

        // A new column of the export is named in the layout, too
        foreach ($mapping->columns as $column) {
            self::assertSame(ColumnCertainty::Certain, $column->certainty, $column->header);
        }
    }

    private static function game(int $number): KeptPuzzleChessGame
    {
        $startedAt = TestClock::now()->modify('-2 days');

        return new KeptPuzzleChessGame(
            gameId: '018f0000-0000-7000-8000-00000000000' . $number,
            startedAt: $startedAt,
            endedAt: $startedAt->modify('+2 hours'),
            sides: [[new PuzzleChessPersonInGame('Ana', null, true)], [new PuzzleChessPersonInGame('Ben', null, false)]],
            seconds: [3723 + $number, 3650],
            winner: 1,
            readersSide: 0,
            isKeptByReader: true,
            puzzle: new PuzzleChessPuzzle('018f0000-0000-7000-8000-0000000000aa', 'Invented Harbour at Dawn', 'Made-up Brand', 500, null),
            isPuzzleSecret: false,
            solvedTimeId: null,
        );
    }
}
