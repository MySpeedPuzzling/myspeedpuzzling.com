<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\DataImport;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Tests\Services\DataImport\ImportTestKit as Kit;
use SpeedPuzzling\Web\Value\DataImport\ColumnCertainty;
use SpeedPuzzling\Web\Value\DataImport\ImportField;
use SpeedPuzzling\Web\Value\DataImport\ImportMapping;
use SpeedPuzzling\Web\Value\DataImport\ImportQuestion;
use SpeedPuzzling\Web\Value\DataImport\ImportSheetOptions;
use SpeedPuzzling\Web\Value\DataImport\KnownExportLayout;
use SpeedPuzzling\Web\Value\DataImport\MappedColumn;
use SpeedPuzzling\Web\Value\DataImport\MisreadText;
use SpeedPuzzling\Web\Value\DataImport\ParsedImportRow;

/**
 * docs/features/data-import/columns.md "Puzzle Tracker's folders": the export since autumn 2026. Every row is made up.
 */
final class PuzzleTrackerFoldersTest extends TestCase
{
    private const array ENGLISH = ['ID', 'Name', 'Folder', 'Brand', 'Piece count', 'Start date', 'End date', 'Time', 'Satisfaction', 'Tags', 'Barcode'];
    private const array SWEDISH = ['ID', 'Namn', 'Mapp', 'Märke', 'Bitantal', 'Startdatum', 'Slutdatum', 'Tid', 'Tillfredsställelse', 'Taggar', 'Streckkod'];
    private const array HUNGARIAN = ['ID', 'Név', 'Mappa', 'Márka', 'Darabszám', 'Kezdés dátuma', 'Befejezés dátuma', 'Idő', 'Elégedettség', 'Címkék', 'Vonalkód'];
    private const array FRENCH = ['ID', 'Nom', 'Dossier', 'Marque', 'Nombre de pièces', 'Date de début', 'Date de fin', 'Temps', 'Satisfaction', 'Étiquettes', 'Code-barres'];

    public function testTheFolderSaysWhatARowIs(): void
    {
        $sheet = (new Kit())->workbook([Kit::sheet('', [
            1 => self::ENGLISH,
            2 => ['1', 'Invented Harbour', 'Completed', 'Trefl', '500', '02.03.2026', '03.03.2026', '1:02:03', '0', '', '5900000000012'],
            3 => ['2', 'Made-up Meadow', 'Waiting list', 'Trefl', '500'],
            4 => ['3', 'Quiet Canal', 'Wish list', 'Trefl', '500'],
            5 => ['4', 'Paper Kites', 'In progress', 'Trefl', '500', '01.03.2026'],
            6 => ['5', 'Tin Robot', 'Completed', 'Trefl', '500', '', '04.03.2026', '', '4'],
        ])])[''];
        $rows = $sheet['rows'];

        self::assertSame(KnownExportLayout::PUZZLE_TRACKER_FOLDERS, $sheet['proposal']->mapping->layout);
        self::assertSame([], $sheet['proposal']->mapping->questions);
        self::assertSame(['both', 'owned', 'wish_list', 'owned', 'both'], self::kinds($rows));
        self::assertSame(['2026-03-03', 3723], [$rows[2]->parsed['date'], $rows[2]->parsed['seconds']]);
        // Day first, "0 stars" is not a rating, and the number of the row is nobody's identity
        self::assertSame(['started_on' => '02.03.2026'], $rows[2]->parsed['custom']);
        self::assertSame(['how_i_liked_it' => '4'], $rows[6]->parsed['custom'] ?? null);
        self::assertNull($rows[2]->sourceRowId);
        self::assertArrayNotHasKey('seconds', $rows[6]->parsed);
    }

    /**
     * @param list<string> $header
     */
    #[DataProvider('provideLanguages')]
    public function testTheExportIsKnownInTheLanguagesOfItsPlayers(array $header, string $completed, string $waiting, string $month): void
    {
        $sheet = (new Kit())->workbook([Kit::sheet('', [
            1 => $header,
            2 => ['1', 'Invented Harbour', $completed, 'Trefl', '500', '', $month, '0:45:10'],
            3 => ['2', 'Made-up Meadow', $waiting, 'Trefl', '500'],
        ])])[''];

        self::assertSame(KnownExportLayout::PUZZLE_TRACKER_FOLDERS, $sheet['proposal']->mapping->layout);
        self::assertSame(['both', 'owned'], self::kinds($sheet['rows']));
        self::assertSame(['2026-05-17', 2710], [$sheet['rows'][2]->parsed['date'], $sheet['rows'][2]->parsed['seconds']]);
    }

    /**
     * @return iterable<string, array{list<string>, string, string, string}>
     */
    public static function provideLanguages(): iterable
    {
        $misread = static fn (string $text): string => self::misread($text);

        yield 'Swedish' => [self::SWEDISH, 'Färdig', 'Väntelista', '17 maj 2026'];
        yield 'Hungarian' => [self::HUNGARIAN, 'Befejezett', 'Várólista', '2026. máj. 17.'];
        yield 'French' => [self::FRENCH, 'Terminé', 'Liste d\'attente', '17 mai 2026'];
        yield 'Hungarian, opened with the wrong encoding' => [array_map($misread, self::HUNGARIAN), 'Befejezett', $misread('Várólista'), $misread('2026. máj. 17.')];
    }

    public function testEveryColumnOfTheFrenchExportIsRead(): void
    {
        $sheet = (new Kit())->workbook([Kit::sheet('', [
            1 => ['ID', 'Nom', 'Dossier', 'Marque', 'Nombre de pièces', 'Type de puzzle', 'Date de début', 'Date de fin', 'Temps', 'Satisfaction', 'Difficulté', 'Qualité', 'Étiquettes', 'Photos', 'Prix', 'Prix de vente', 'Pièces manquantes', 'Artiste', 'Lieu d\'achat', 'Notes', 'Code-barres'],
            2 => ['1', 'Invented Harbour', 'Terminé', 'Trefl', '500', '', '30 août 2025', '01 déc. 2025', '1h 7min 9s', '4', '3', '5', '#2pers', '', '12', '', '1', '', 'Marché', 'Une note', '5900000000012'],
            3 => ['2', 'Made-up Meadow', 'Liste d\'attente', 'Trefl', '500'],
        ])])[''];
        $row = $sheet['rows'][2];

        self::assertSame(['both', 'owned'], self::kinds($sheet['rows']));
        self::assertSame([[], []], [$row->problems, $sheet['rows'][3]->problems]);
        self::assertSame(['2025-12-01', 4029, 'duo'], [$row->parsed['date'], $row->parsed['seconds'], $row->parsed['type']]);
        self::assertIsArray($row->parsed['custom']);
        self::assertEqualsCanonicalizing(
            ['started_on', 'how_i_liked_it', 'how_hard_it_felt', 'quality', 'my_tags', 'price_paid', 'missing_pieces', 'bought_from', 'private_notes'],
            array_keys($row->parsed['custom']),
        );
        // The row's number, the price it was sold for and the artist are not imported - and nothing else is left over
        self::assertSame(['ID', 'Prix de vente', 'Artiste'], array_values(array_map(
            static fn (MappedColumn $column): string => $column->header,
            array_filter($sheet['proposal']->mapping->columns, static fn (MappedColumn $column): bool => $column->field === null && $column->role === null),
        )));
    }

    #[DataProvider('provideStorageHeaders')]
    public function testTheStoragePlaceIsReadUnderBothOfItsHeaders(string $header): void
    {
        $sheet = (new Kit())->workbook([Kit::sheet('', [
            1 => ['ID', 'Name', 'Folder', 'Brand', 'Piece count', $header, 'Place of purchase'],
            2 => ['1', 'Invented Harbour', 'Waiting list', 'Trefl', '500', 'Top shelf', 'Toy fair'],
        ])])[''];

        self::assertSame(KnownExportLayout::PUZZLE_TRACKER_FOLDERS, $sheet['proposal']->mapping->layout);
        self::assertEquals(['where_it_is' => 'Top shelf', 'bought_from' => 'Toy fair'], $sheet['rows'][2]->parsed['custom'] ?? null);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideStorageHeaders(): iterable
    {
        yield 'Storage Location' => ['Storage Location'];
        yield 'Location' => ['Location'];
    }

    public function testAColumnTheAppAddedIsAskedAboutAndTheOnesLeftOutOnPurposeAreNot(): void
    {
        $core = ['ID', 'Name', 'Folder', 'Brand', 'Piece count'];
        $leftOut = ['Artist', 'Konstnär', 'Artiste', 'Sell Price', 'Försäljningspris', 'Prix de vente', 'Pieces per min (ppm)'];
        $sheet = (new Kit())->workbook([Kit::sheet('', [
            1 => [...$core, ...$leftOut, 'Mood', 'Tags', 'Tags'],
            2 => ['1', 'Invented Harbour', 'Waiting list', 'Trefl', '500', ...array_fill(0, count($leftOut), 'x'), 'calm', '#club', '#other'],
        ])])[''];
        $mapping = $sheet['proposal']->mapping;
        $unknown = array_values(array_filter($mapping->columns, static fn (MappedColumn $column): bool => $column->certainty !== ColumnCertainty::Certain));

        self::assertSame(KnownExportLayout::PUZZLE_TRACKER_FOLDERS, $mapping->layout);
        self::assertSame([['Mood', MappedColumn::BY_NOTHING], ['Tags', MappedColumn::BY_DUPLICATE]], array_map(static fn (MappedColumn $column): array => [$column->header, $column->reason], $unknown));
        // We hear about the new one only: a column that is there twice is not news about the app
        self::assertSame(['Mood'], array_map(static fn (MappedColumn $column): string => $column->header, $mapping->columnsNewInKnownExport()));
        // The rest of the file is read as ever, nothing waits
        self::assertSame([], $mapping->questions);
        self::assertSame(['owned'], self::kinds($sheet['rows']));
    }

    /**
     * Fields a player made in the app, as seen in a real file: the one that says "unboxed" is read, the two we have no
     * place for are left out - and "Solve Type" stays a question, because its words can decide what a result is.
     */
    public function testFieldsAPlayerMadeInTheAppAreReadLeftOutOrAskedAbout(): void
    {
        $core = ['ID', 'Name', 'Folder', 'Brand', 'Piece count', 'End date', 'Time'];
        $sheet = (new Kit())->workbook([Kit::sheet('', [
            1 => [...$core, 'Shape', 'Material', 'Solve Type', 'Unboxed (Relax)'],
            2 => ['1', 'Invented Harbour', 'Completed', 'Trefl', '500', '03.03.2026', '1:02:03', 'Panorama', 'Wooden', 'Relax', 'Yes'],
            3 => ['2', 'Made-up Meadow', 'Completed', 'Trefl', '500', '04.03.2026', '', '', '', 'Relax', 'Yes'],
            4 => ['3', 'Quiet Canal', 'Completed', 'Trefl', '500', '05.03.2026', '1:02:04', 'Irregular', '', '', ''],
        ])])[''];
        $mapping = $sheet['proposal']->mapping;

        self::assertSame(KnownExportLayout::PUZZLE_TRACKER_FOLDERS, $mapping->layout);
        self::assertSame([ImportField::SolvedWithoutBox, ColumnCertainty::Certain], [$mapping->columns[10]->field, $mapping->columns[10]->certainty]);
        self::assertSame(['Solve Type'], array_map(static fn (MappedColumn $column): string => $column->header, $mapping->columnsNewInKnownExport()));
        self::assertSame([true, true, null], array_map(static fn (int $number): mixed => $sheet['rows'][$number]->parsed['withoutBox'] ?? null, [2, 3, 4]));

        foreach ([2, 3, 4] as $number) {
            self::assertSame([], $sheet['rows'][$number]->problems);
            self::assertArrayNotHasKey('custom', $sheet['rows'][$number]->parsed);
        }
    }

    public function testColumnsThePlayerLeftOutAndAnotherOrderAreStillTheExport(): void
    {
        self::assertSame(KnownExportLayout::PUZZLE_TRACKER_FOLDERS, KnownExportLayout::matching(['Barcode', 'Piece count', 'Brand', 'Folder', 'Name', 'ID'])?->id);
        self::assertNull(KnownExportLayout::matching(['Name', 'Folder', 'Brand', 'Piece count']));
        self::assertNull(KnownExportLayout::matching(['ID', 'Name', 'Brand', 'Pieces', 'Time']));
    }

    public function testOnlyATextThatWasMisreadIsRepaired(): void
    {
        self::assertSame('Idő', MisreadText::repaired(self::misread('Idő')));
        self::assertSame('Várólista', MisreadText::repaired(self::misread('Várólista')));

        foreach (['Café', 'Märke', 'Nature™ – “Harbour”', 'Šípková Růženka', 'パズル', 'plain'] as $right) {
            self::assertSame($right, MisreadText::repaired($right));
        }
    }

    public function testTagsStandingTogetherSaySoloPairOrTeam(): void
    {
        $row = static fn (string $id, string $tags): array => [$id, 'Harbour ' . $id, 'Completed', 'Trefl', '500', '', '0' . $id . '.03.2026', '0:45:10', '', $tags];
        $rows = (new Kit())->workbook([Kit::sheet('', [
            1 => self::ENGLISH,
            2 => $row('1', '#individualspeed#club'),
            3 => $row('2', '#club#PairsSpeed'),
            4 => $row('3', '#4pers'),
            5 => $row('4', '#club'),
            6 => $row('5', '#1pers#2pers'),
        ])])['']['rows'];

        self::assertSame(['solo', 'duo', 'team', 'solo'], array_map(static fn (int $number): mixed => $rows[$number]->parsed['type'] ?? null, [2, 3, 4, 5]));
        // Two tags that contradict each other are never decided by us
        self::assertSame('type_unknown', $rows[6]->problems[0]['code'] ?? null);
    }

    public function testSolvesWithoutADayAreAskedAboutOnceAndWaitUntilThen(): void
    {
        $kit = new Kit();
        $sample = Kit::sheet('', [
            1 => self::ENGLISH,
            2 => ['1', 'Invented Harbour', 'Completed', 'Trefl', '500', '', '', '0:45:10'],
            3 => ['2', 'Made-up Meadow', 'Completed', 'Trefl', '500'],
            4 => ['3', 'Quiet Canal', 'Completed', 'Trefl', '500', '', '03.03.2026', '0:50:00'],
            5 => ['4', 'Paper Kites', 'Waiting list', 'Trefl', '500'],
        ]);
        $proposal = $kit->analyser->analyse($sample);
        [$options, $questions] = $kit->decisions->settle($proposal->mapping, $proposal->options, '', $sample->rows);

        self::assertSame(['undated_solves'], array_map(static fn (ImportQuestion $question): string => $question->type->value, $questions));
        self::assertSame(2, $questions[0]->rows);
        self::assertTrue($questions[0]->accepts('2025'));
        self::assertTrue($questions[0]->accepts(ImportQuestion::COLLECTION_ONLY));
        self::assertFalse($questions[0]->accepts('some year'));

        $asking = $proposal->mapping->withQuestions($questions);
        $parse = static fn (ImportMapping $mapping, ImportSheetOptions $with): array => array_map(
            static fn (int $number): ParsedImportRow => $kit->parser->parse($number, $sample->rows[$number], $mapping, $with, $proposal->valueAnswers),
            [2 => 2, 3 => 3, 4 => 4, 5 => 5],
        );

        $waiting = $parse($asking, $options);
        self::assertSame(['date_none_open', 'date_none_open', null, null], array_map(static fn (ParsedImportRow $row): mixed => $row->problems[0]['code'] ?? null, array_values($waiting)));

        // A year: both are results of that year, the time is kept
        $dated = $parse($proposal->mapping, $options->withUndated(2025));
        self::assertSame(['both', 'both', 'both', 'owned'], array_map(static fn (ParsedImportRow $row): string => $row->kind->value, array_values($dated)));
        self::assertSame(['2025', 'year', 2710], [$dated[2]->parsed['date'], $dated[2]->parsed['datePrecision'], $dated[2]->parsed['seconds']]);
        self::assertSame('2026-03-03', $dated[4]->parsed['date']);

        // Collection only: no result is made of the two
        $owned = $parse($proposal->mapping, $options->withUndated(ImportQuestion::COLLECTION_ONLY));
        self::assertSame(['owned', 'owned', 'both', 'owned'], array_map(static fn (ParsedImportRow $row): string => $row->kind->value, array_values($owned)));

        // ... and the answer is stored, and not asked again
        $stored = ImportSheetOptions::fromArray($options->withUndated(2025)->toArray());
        self::assertSame(2025, $stored->undated);
        self::assertSame([], $kit->decisions->settle($proposal->mapping, $stored, '', $sample->rows)[1]);
    }

    public function testAnExportWithoutATimeAndADateColumnAsksToo(): void
    {
        $kit = new Kit();
        $sample = Kit::sheet('', [
            1 => ['ID', 'Name', 'Folder', 'Brand', 'Piece count'],
            2 => ['1', 'Invented Harbour', 'Completed', 'Trefl', '500'],
            3 => ['2', 'Made-up Meadow', 'Waiting list', 'Trefl', '500'],
        ]);
        $proposal = $kit->analyser->analyse($sample);
        $questions = $kit->decisions->settle($proposal->mapping, $proposal->options, '', (static fn (): \Generator => yield from $sample->rows)())[1];

        self::assertSame([['undated_solves', 1]], array_map(static fn (ImportQuestion $question): array => [$question->type->value, $question->rows], $questions));
    }

    public function testAFolderWeDoNotKnowAndAWaitingPuzzleWithASolveDateAreAsked(): void
    {
        $rows = (new Kit())->workbook([Kit::sheet('', [
            1 => self::ENGLISH,
            2 => ['1', 'Invented Harbour', 'Abandoned', 'Trefl', '500'],
            3 => ['2', 'Made-up Meadow', 'Waiting list', 'Trefl', '500', '', '03.03.2026', '0:45:10'],
        ])])['']['rows'];

        self::assertSame(['status_unknown', 'status_with_date'], [$rows[2]->problems[0]['code'] ?? null, $rows[3]->problems[0]['code'] ?? null]);
    }

    public function testAColumnOfStatusWordsIsTheStatusWhateverItsHeader(): void
    {
        $words = ['Completed', 'Completed', 'Waiting list', 'Completed', 'Wish list', 'Completed'];
        $rows = [1 => ['Puzzle', 'Brand', 'Pieces', 'Folder', 'Date', 'Time']];
        $shelves = [1 => ['Puzzle', 'Brand', 'Pieces', 'Collection']];

        foreach ($words as $index => $word) {
            $solved = $word === 'Completed';
            $rows[] = ['Harbour ' . $index, 'Trefl', 500, $word, $solved ? Kit::date('2026-03-0' . ($index + 1)) : '', $solved ? Kit::duration(2700 + $index) : ''];
            $shelves[] = ['Harbour ' . $index, 'Trefl', 500, $index % 2 === 0 ? 'Landscapes' : 'New'];
        }

        $kit = new Kit();
        self::assertSame(['both', 'both', 'owned', 'both', 'wish_list', 'both'], array_map(
            // (A list that says "result" without the shelf makes results; the point is that none is lost)
            static fn (string $kind): string => $kind === 'result' ? 'both' : $kind,
            self::kinds($kit->workbook([Kit::sheet('Mine', $rows)])['Mine']['rows']),
        ));
        // A real collection column stays one
        self::assertNull($kit->analyser->analyse(Kit::sheet('Shelves', $shelves))->mapping->column(ImportField::Status));
    }

    public function testAFrenchFolderIsFoundByItsValuesWhenTheHeadersAreNotTheExports(): void
    {
        // Without the "ID" column the sheet is not the known export any more
        $rows = [1 => ['Nom', 'Dossier', 'Marque', 'Nombre de pièces', 'Date de fin', 'Temps']];

        foreach (range(1, 6) as $number) {
            $rows[] = $number === 4
                ? ['Harbour ' . $number, 'Liste d\'attente', 'Trefl', '500']
                : ['Harbour ' . $number, 'Terminé', 'Trefl', '500', '0' . $number . ' mars 2025', '45min ' . $number . 's'];
        }

        $sheet = (new Kit())->workbook([Kit::sheet('', $rows)])[''];

        self::assertNull($sheet['proposal']->mapping->layout);
        self::assertSame('Dossier', $sheet['proposal']->mapping->column(ImportField::Status)?->header);
        self::assertSame('owned', $sheet['rows'][5]->kind->value);
    }

    /**
     * @param array<int, ParsedImportRow> $rows
     *
     * @return list<string>
     */
    private static function kinds(array $rows): array
    {
        return array_values(array_map(static fn (ParsedImportRow $row): string => $row->kind->value, array_filter($rows, static fn (ParsedImportRow $row): bool => $row->isData())));
    }

    /**
     * The text as a program that takes UTF-8 for Windows-1252 shows it (bytes it has no character for stay controls).
     */
    private static function misread(string $text): string
    {
        $shown = '';

        foreach (str_split($text) as $byte) {
            $character = @iconv('CP1252', 'UTF-8', $byte);
            $shown .= $character === false || $character === '' ? mb_chr(ord($byte)) : $character;
        }

        return $shown;
    }
}
