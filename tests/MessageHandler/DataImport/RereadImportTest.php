<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\DataImport;

use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Value\DataImportLimits;
use SpeedPuzzling\Web\Entity\DataImportSheet;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\ConfirmImportMapping;
use SpeedPuzzling\Web\Message\ConfirmImportUploaded;
use SpeedPuzzling\Web\Message\ParseImportSheet;
use SpeedPuzzling\Web\Message\RereadImport;
use SpeedPuzzling\Web\Message\StartImport;
use SpeedPuzzling\Web\Message\StartImportSheetOver;
use SpeedPuzzling\Web\Query\GetImportAddScreen;
use SpeedPuzzling\Web\Query\GetImportRowsToFix;
use SpeedPuzzling\Web\Services\DataImport\ImportFileStorage;
use SpeedPuzzling\Web\Tests\Controller\DataImport\ImportedWorkbookScenario;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\DataImport\KnownExportLayout;
use SpeedPuzzling\Web\Value\DataImport\RereadImportOutcome;
use SpeedPuzzling\Web\Value\DataImportFileKind;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * docs/features/data-import/layouts.md "Read before we knew it": an export that was read by guessing is read again
 * as what it is - and adds only what is missing. Every row is made up.
 */
final class RereadImportTest extends KernelTestCase
{
    use ImportAddingScenario;
    use ImportedWorkbookScenario;
    use UnlistedScenario;

    private const string HEADER = 'ID,Name,Folder,Brand,Piece count,End date,Time,Tags';
    private const string FILE = self::HEADER . "\n"
        . "1,Zq Reread Alpha,Completed,Zqreread,500,03.03.2026,0:45:10,\n"
        . "2,Zq Reread Beta,Completed,Zqreread,500,04.03.2026,0:50:00,#PairsSpeed\n"
        . "3,Zq Reread Gamma,Waiting list,Zqreread,500,,,\n";

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testPuzzlesAddedAsOwnedOnlyGetTheirMissingResultsFromTheSameFile(): void
    {
        $player = $this->playerWithCatalogue('owned');
        $old = $this->uploaded($player);
        $this->asReadBefore($old, 'owned');
        $this->pair($old);
        $this->addAndWork($old, $player);

        // What the players were left with: three puzzles, not one result
        self::assertSame([0, 3], [count($this->resultsOf($player)), $this->owned($player)]);

        // The file is long gone - the rows are what is read again
        self::getContainer()->get(Filesystem::class)->delete(ImportFileStorage::objectKey($player->id->toString(), $old, DataImportFileKind::Csv));
        self::assertSame(RereadImportOutcome::AsNewImport, $this->reread($old));
        $this->workImportsQueue();
        // Asked for twice: the good one is there
        self::assertSame(RereadImportOutcome::NothingBetter, $this->reread($old));
        $new = $this->newestImport($player);
        self::assertNotSame($old, $new);
        self::assertSame('setting_up', $this->pairingDatabase()->fetchOne('SELECT status FROM data_import WHERE id = :id', ['id' => $new]));
        self::assertSame(KnownExportLayout::PUZZLE_TRACKER_FOLDERS, $this->layoutOf($new));
        // Nothing is added before the player says so
        self::assertSame([], $this->resultsOf($player));

        $this->pair($new);
        $this->addAndWork($new, $player);

        // The solo result is there, the shelf is as it was - and a pair without a partner waits for a name
        self::assertSame([[2710, 'solo']], array_map(static fn (array $result): array => [$result['seconds_to_solve'], $result['puzzling_type']], $this->resultsOf($player)));
        self::assertSame(3, $this->owned($player));
        self::assertSame('waiting', $this->pairingDatabase()->fetchOne('SELECT state FROM data_import_row WHERE import_id = :id AND row_number = 3', ['id' => $new]));

        // Once more adds nothing
        $this->addAndWork($new, $player);
        self::assertCount(1, $this->resultsOf($player));
        self::assertSame(3, $this->owned($player));

        // The file brought a third time by the player is the good one they have
        $third = $this->uploaded($player);
        self::assertSame(['discarded', $new], $this->pairingDatabase()->fetchNumeric('SELECT status, same_file_as_import_id FROM data_import WHERE id = :id', ['id' => $third]));
    }

    public function testThePlayerCanBringTheSameFileAgainThemselves(): void
    {
        $player = $this->playerWithCatalogue('again');
        $old = $this->uploaded($player);
        $this->asReadBefore($old, 'owned');

        $new = $this->uploaded($player);

        self::assertSame('setting_up', $this->pairingDatabase()->fetchOne('SELECT status FROM data_import WHERE id = :id', ['id' => $new]));
        self::assertSame(KnownExportLayout::PUZZLE_TRACKER_FOLDERS, $this->layoutOf($new));
    }

    public function testAnImportNothingWasMadeOfIsReadAgainInPlaceAndKeepsThePlayersDecisions(): void
    {
        $player = $this->playerWithCatalogue('place');
        $import = $this->uploaded($player);
        $this->asReadBefore($import, 'owned');
        $this->pair($import);
        // The player said which puzzle one of them is
        $chosen = $this->seedCataloguePuzzle('Zq Reread Chosen By Hand', 500);
        $this->pairingDatabase()->executeStatement(
            "UPDATE data_import_puzzle SET choice = 'catalogue', puzzle_id = :puzzle, decided_how = 'player', decided_at = :now WHERE import_id = :id AND name = 'Zq Reread Alpha'",
            ['puzzle' => $chosen, 'id' => $import, 'now' => TestClock::sqlParameter()],
        );

        self::assertSame(RereadImportOutcome::InPlace, $this->reread($import));
        $this->workImportsQueue();
        $this->pair($import);

        self::assertSame(KnownExportLayout::PUZZLE_TRACKER_FOLDERS, $this->layoutOf($import));
        self::assertSame(['both', 'both', 'owned'], $this->kindsOf($import));
        self::assertSame($chosen, $this->importPuzzle($import, 'Zq Reread Alpha')['puzzle_id']);
        self::assertSame([], $this->resultsOf($player));

        // Read well now: there is nothing to do a second time
        self::assertSame(RereadImportOutcome::NothingBetter, $this->reread($import));
    }

    /**
     * The rows that made results say "and I own it" now. Read in place they could not: a row that was added keeps what
     * it is, and its puzzle would never get into the collection.
     */
    public function testResultsMadeAlreadyStayAndTheirPuzzlesGoIntoTheCollection(): void
    {
        $player = $this->playerWithCatalogue('results');
        $import = $this->uploaded($player);
        $this->asReadBefore($import, 'result');
        $this->pair($import);
        $alpha = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_row WHERE import_id = :id AND row_number = 2', ['id' => $import]);
        self::assertIsString($alpha);
        $this->addAndWork($import, $player, [$alpha]);
        $results = $this->resultsOf($player);
        self::assertCount(1, $results);
        self::assertSame(0, $this->owned($player));
        // The piece count of another one was wrong in the file, and the player typed the right one
        $this->pairingDatabase()->executeStatement("UPDATE data_import_row SET answers = '{\"pieces\": {\"text\": \"500\", \"value\": 500}}', cells = REPLACE(CAST(cells AS TEXT), '500', '3')::jsonb WHERE import_id = :id AND row_number = 4", ['id' => $import]);

        self::assertSame(RereadImportOutcome::AsNewImport, $this->reread($import));
        $this->workImportsQueue();
        $new = $this->newestImport($player);
        self::assertNotSame($import, $new);
        $this->pair($new);
        self::assertSame(['both', 'both', 'owned'], $this->kindsOf($new));
        $this->addAndWork($new, $player);

        // The same result, untouched - and its puzzle is in the collection, the one with the typed piece count too. The
        // pair without a partner waits for a name.
        self::assertSame('added', $this->rowNow($alpha)['state']);
        self::assertSame($results, $this->resultsOf($player));
        self::assertSame(
            ['Zq Reread Alpha', 'Zq Reread Gamma'],
            $this->pairingDatabase()->fetchFirstColumn('SELECT puzzle.name FROM collection_item JOIN puzzle ON puzzle.id = collection_item.puzzle_id WHERE collection_item.player_id = :id ORDER BY puzzle.name', ['id' => $player->id->toString()]),
        );
        self::assertSame('waiting', $this->pairingDatabase()->fetchOne('SELECT state FROM data_import_row WHERE import_id = :id AND row_number = 3', ['id' => $new]));
    }

    /**
     * Read again, a row that was added would be a question now (two tags that say two things). There is nothing to answer
     * about it: counted, the import's page would send the player to an empty page for ever.
     */
    public function testARowAddedAlreadyIsNeverCountedAsOneThatNeedsALook(): void
    {
        $player = $this->playerWithCatalogue('look');
        $import = $this->uploaded($player, self::HEADER . "\n1,Zq Reread Alpha,Completed,Zqreread,500,03.03.2026,0:45:10,#Individualspeed#PairsSpeed\n2,Zq Reread Beta,Completed,Zqreread,500,04.03.2026,0:50:00,#Individualspeed#PairsSpeed\n");
        $this->asReadBefore($import, 'result');
        $this->pairingDatabase()->executeStatement('UPDATE data_import_row SET problems = NULL WHERE import_id = :id', ['id' => $import]);
        $this->pair($import);
        $alpha = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_row WHERE import_id = :id AND row_number = 2', ['id' => $import]);
        self::assertIsString($alpha);
        $this->addAndWork($import, $player, [$alpha]);
        self::assertCount(1, $this->resultsOf($player));

        // "Start over for this sheet", as the player taps it
        $sheet = $this->sheetOf($import);
        $this->emptyQueue();
        $this->pairingEntityManager()->clear();
        $this->bus()->dispatch(new StartImportSheetOver($import, $player->id->toString(), $sheet, $this->pairingCount('SELECT mapping_version FROM data_import_sheet WHERE id = :id', ['id' => $sheet])));
        $this->workImportsQueue();

        // Only the one that waits is asked about - as the page that lists them has it
        self::assertSame([1, 1], $this->pairingDatabase()->fetchNumeric('SELECT rows_understood, rows_need_look FROM data_import_sheet WHERE id = :id', ['id' => $this->sheetOf($import)]));
        self::assertSame(1, self::getContainer()->get(GetImportRowsToFix::class)->groups($import, $player->id->toString(), 50, 0)['total']);
    }

    public function testAnImportReadWellIsLeftAlone(): void
    {
        $player = $this->playerWithCatalogue('well');
        $import = $this->uploaded($player);

        self::assertSame(RereadImportOutcome::NothingBetter, $this->reread($import));
        self::assertSame($import, $this->newestImport($player));
    }

    public function testTheAnswerAboutSolvesWithoutADayMakesThemResultsOfThatYear(): void
    {
        $player = $this->playerWithCatalogue('undated');
        $import = $this->uploaded($player, self::HEADER . "\n1,Zq Reread Alpha,Completed,Zqreread,500,,0:45:10,\n2,Zq Reread Beta,Completed,Zqreread,500,,,\n");
        $sheet = $this->sheetOf($import);
        self::assertSame(2, $this->pairingCount('SELECT rows_waiting FROM data_import_sheet WHERE id = :id', ['id' => $sheet]));

        $this->bus()->dispatch(new ConfirmImportMapping($import, $player->id->toString(), $sheet, 1, answers: ['undated_solves' => '2025']));
        $this->workImportsQueue();
        $this->pair($import);
        $this->addAndWork($import, $player);

        self::assertSame(
            [[2710, 'year'], [null, 'year']],
            array_map(static fn (array $result): array => [$result['seconds_to_solve'], $result['finished_at_precision']], $this->resultsOf($player)),
        );
    }

    public function testAYearForAllUndatedSolvesNeverDoublesAPuzzleThatIsSolvedAlready(): void
    {
        $player = $this->playerWithCatalogue('solved');
        $alpha = $this->pairingDatabase()->fetchOne("SELECT id FROM puzzle WHERE name = 'Zq Reread Alpha'");
        self::assertIsString($alpha);
        $this->typedResult($player, $alpha, '2024-02-02', 3000);
        $import = $this->uploaded($player, self::HEADER . "\n1,Zq Reread Alpha,Completed,Zqreread,500,,,\n2,Zq Reread Beta,Completed,Zqreread,500,,,\n");

        $add = $this->commandOf('myspeedpuzzling:add-import-rows');
        $add->execute(['importId' => $import, '--undated' => '2025']);
        self::assertStringContainsString('answered', $add->getDisplay());
        $this->workImportsQueue();
        $this->pair($import);
        $add->execute(['importId' => $import]);
        self::assertStringContainsString('started', $add->getDisplay());
        $batch = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_batch WHERE import_id = :id', ['id' => $import]);
        self::assertIsString($batch);
        $this->work($batch);

        // The other puzzle has its result; the one that is solved here already is asked about, with that result beside
        self::assertCount(2, $this->resultsOf($player));
        $row = $this->pairingDatabase()->fetchOne("SELECT id FROM data_import_row WHERE import_id = :id AND failure = 'similar_result_exists' AND row_number = 2", ['id' => $import]);
        self::assertIsString($row);
        $beside = self::getContainer()->get(GetImportAddScreen::class)->resultsBeside($import, $player->id->toString(), [$row]);
        self::assertSame([3000], array_column($beside[$row] ?? [], 'seconds'));
    }

    public function testWhatThePlayerRemovedOrSaidSinceStaysSoWhenTheRowsAreReadAgain(): void
    {
        $player = $this->playerWithCatalogue('removed');
        $import = $this->uploaded($player, self::FILE . "4,Zq Reread Delta,Completed,Zqreread,500,05.03.2026,0:55:07,\n");
        $this->asReadBefore($import, 'owned');
        $this->pair($import);
        $database = $this->pairingDatabase();
        // The player typed another day, and said "a puzzle I own" of a status that was not understood
        $database->executeStatement("UPDATE data_import_row SET answers = CAST(:answers AS JSONB) WHERE import_id = :id AND row_number = 2", [
            'answers' => '{"solved_on": {"text": "2026-03-09", "value": "2026-03-09"}, "status": {"text": "owned", "value": "owned"}, "addAnyway": {"codes": []}}',
            'id' => $import,
        ]);
        $this->addAndWork($import, $player, $this->rowIds($import, [2, 3, 4]));
        $database->executeStatement("UPDATE data_import_row SET state = 'left_out', answers = '{\"leftOut\": true}' WHERE import_id = :id AND row_number = 5", ['id' => $import]);
        // They took two of the puzzles out of the collection since
        $database->executeStatement("DELETE FROM collection_item WHERE player_id = :player AND puzzle_id IN (SELECT id FROM puzzle WHERE name IN ('Zq Reread Alpha', 'Zq Reread Gamma'))", ['player' => $player->id->toString()]);
        self::assertSame(1, $this->owned($player));

        self::assertSame(RereadImportOutcome::AsNewImport, $this->reread($import));
        $this->workImportsQueue();
        $new = $this->newestImport($player);
        $this->pair($new);
        $this->addAndWork($new, $player);

        // The solve is added on the day they typed; no puzzle comes back, and what was left out stays left out
        self::assertSame(['2026-03-09'], $database->fetchFirstColumn('SELECT CAST(CAST(finished_at AS DATE) AS TEXT) FROM puzzle_solving_time WHERE player_id = :id', ['id' => $player->id->toString()]));
        self::assertSame(1, $this->owned($player));
        self::assertSame(
            ['added', 'waiting', 'left_out', 'left_out'],
            $database->fetchFirstColumn('SELECT state FROM data_import_row WHERE import_id = :id AND row_number > 1 ORDER BY row_number', ['id' => $new]),
        );
    }

    public function testChosenRowsAreTakenBackInThePlayersPlace(): void
    {
        $player = $this->playerWithCatalogue('takeback');
        $import = $this->uploaded($player);
        $this->asReadBefore($import, 'owned');
        $this->pair($import);
        $this->addAndWork($import, $player);
        $row = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_row WHERE import_id = :id AND row_number = 4', ['id' => $import]);
        self::assertIsString($row);

        $undo = $this->commandOf('myspeedpuzzling:undo-import-rows');
        $undo->execute(['importId' => $import, 'reason' => 'The player asked', 'rowIds' => [$row]]);
        self::assertStringContainsString('started: 1 rows', $undo->getDisplay());
        $undoId = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_undo WHERE import_id = :id', ['id' => $import]);
        self::assertIsString($undoId);
        $this->workUndo($undoId);

        self::assertSame(2, $this->owned($player));
        self::assertSame('waiting', $this->rowNow($row)['state']);
    }

    public function testAMovedPuzzleStaysWhereItIsAndARemovedWishOnlyStopsAWish(): void
    {
        $player = $this->playerWithCatalogue('moved');
        $import = $this->uploaded($player, self::HEADER . "\n1,Zq Reread Alpha,Completed,Zqreread,500,03.03.2026,0:45:10,\n2,Zq Reread Beta,Completed,Zqreread,500,04.03.2026,0:50:07,\n3,Zq Reread Gamma,Wish list,Zqreread,500,,,\n");
        $this->asReadBefore($import, 'owned');
        $this->pair($import);
        $this->addAndWork($import, $player);
        $database = $this->pairingDatabase();
        // Alpha was moved to a collection of theirs; Beta and Gamma were read as wishes, and those wishes are gone
        $shelf = Uuid::uuid7()->toString();
        $database->insert('collection', ['id' => $shelf, 'player_id' => $player->id->toString(), 'name' => 'Zq Shelf', 'visibility' => 'private', 'created_at' => TestClock::sqlParameter()]);
        $database->executeStatement("UPDATE collection_item SET collection_id = :shelf WHERE player_id = :player AND puzzle_id = (SELECT id FROM puzzle WHERE name = 'Zq Reread Alpha')", ['shelf' => $shelf, 'player' => $player->id->toString()]);
        $database->executeStatement("UPDATE data_import_row SET kind = 'wish_list', wish_list_item_id = collection_item_id, collection_item_id = NULL WHERE import_id = :id AND row_number IN (3, 4)", ['id' => $import]);
        $database->executeStatement('DELETE FROM collection_item WHERE player_id = :player AND collection_id IS NULL', ['player' => $player->id->toString()]);

        self::assertSame(RereadImportOutcome::AsNewImport, $this->reread($import));
        $this->workImportsQueue();
        $new = $this->newestImport($player);
        $this->pair($new);
        $this->addAndWork($new, $player);

        self::assertSame([2710, 3007], array_column($this->resultsOf($player), 'seconds_to_solve'));
        // Alpha is on the shelf once, Beta came with its solve, and Gamma is no wish again
        self::assertSame(2, $this->owned($player));
        self::assertSame(0, $this->pairingCount('SELECT COUNT(*) FROM wish_list_item WHERE player_id = :id', ['id' => $player->id->toString()]));
    }

    public function testAPuzzleOfTheirOwnListIsNotPutThereTwiceWhenItsBrandIsReadNow(): void
    {
        $player = $this->playerWithCatalogue('ownlist');
        $import = $this->uploaded($player, self::HEADER . "\n1,Zq Reread Nowhere,Completed,Zqnobrand,750,03.03.2026,0:45:10,#PairsSpeed\n2,Zq Reread Alpha,Waiting list,Zqreread,500,,,\n3,Zq Reread Nowhere,Completed,Zqnobrand,750,04.04.2026,0:40:00,\n");
        // Read as solo solves, and the brand was not seen
        $this->asReadBefore($import, 'both', ['Folder', 'Brand', 'Tags']);
        $this->pair($import);
        $this->keepUnlisted($import, $player, 'Zq Reread Nowhere');
        $this->addAndWork($import, $player, $this->rowIds($import, [2]));
        $this->pairingDatabase()->executeStatement("UPDATE data_import_row SET kind = 'owned' WHERE import_id = :id AND row_number = 2", ['id' => $import]);
        $puzzle = $this->unlistedPuzzle($player, 'Zq Reread Nowhere');
        self::assertNull($puzzle['brand_text']);
        self::assertSame(['solo'], array_column($this->unlistedResults($puzzle['id']), 'puzzling_type'));

        self::assertSame(RereadImportOutcome::AsNewImport, $this->reread($import));
        $this->workImportsQueue();
        $new = $this->newestImport($player);
        $this->pair($new);
        $this->keepUnlisted($new, $player, 'Zq Reread Nowhere');
        // The second solve made nothing the first time - and is added first now
        $this->addAndWork($new, $player, $this->rowIds($new, [4]));
        $this->addAndWork($new, $player, $this->rowIds($new, [2]));

        self::assertSame('added', $this->rowNow($this->rowIds($new, [4])[0])['state']);
        self::assertSame('already_yours', $this->rowNow($this->rowIds($new, [2])[0])['state']);
        self::assertSame(1, $this->pairingCount('SELECT COUNT(*) FROM unlisted_puzzle WHERE player_id = :id', ['id' => $player->id->toString()]));
        self::assertEqualsCanonicalizing([2710, 2400], array_column($this->unlistedResults($puzzle['id']), 'seconds_to_solve'));
        self::assertCount(1, $this->unlistedMarks($puzzle['id']));
    }

    public function testACopyWhoseSetUpFailedIsSetUpWhenAskedForAgain(): void
    {
        $player = $this->playerWithCatalogue('stuck');
        $import = $this->uploaded($player);
        $this->asReadBefore($import, 'owned');
        $this->pair($import);
        $this->addAndWork($import, $player);

        self::assertSame(RereadImportOutcome::AsNewImport, $this->reread($import));
        $stuck = $this->newestImport($player);
        self::assertNull($this->layoutOf($stuck));
        // Given up after all its attempts (reread() empties the queue before it asks again)
        $this->pairingDatabase()->update('data_import_sheet', ['set_up_failure' => DataImportSheet::SET_UP_PROPOSAL_FAILED, 'set_up_attempts' => DataImportLimits::MAX_SET_UP_ATTEMPTS], ['import_id' => $stuck]);
        $this->pairingEntityManager()->clear();
        self::assertSame(RereadImportOutcome::AsNewImport, $this->reread($import));
        $this->workImportsQueue();

        self::assertSame($stuck, $this->newestImport($player));
        self::assertSame(KnownExportLayout::PUZZLE_TRACKER_FOLDERS, $this->layoutOf($stuck));
        self::assertSame(RereadImportOutcome::NothingBetter, $this->reread($import));
    }

    /**
     * @param list<int> $numbers
     *
     * @return list<string>
     */
    private function rowIds(string $importId, array $numbers): array
    {
        $ids = [];

        foreach ($numbers as $number) {
            $id = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_row WHERE import_id = :id AND row_number = :number', ['id' => $importId, 'number' => $number]);
            self::assertIsString($id);
            $ids[] = $id;
        }

        return $ids;
    }

    private function commandOf(string $name): CommandTester
    {
        self::assertNotNull(self::$kernel);

        return new CommandTester((new Application(self::$kernel))->find($name));
    }

    private function playerWithCatalogue(string $name): Player
    {
        $player = $this->seedPairingPlayer('reread-' . $name);
        $brand = $this->seedBrand('Zqreread');

        foreach (['Zq Reread Alpha', 'Zq Reread Beta', 'Zq Reread Gamma'] as $puzzle) {
            $this->seedCataloguePuzzle($puzzle, 500, $brand);
        }

        return $player;
    }

    private function uploaded(Player $player, string $content = self::FILE): string
    {
        $this->emptyQueue();
        $importId = Uuid::uuid7()->toString();
        $playerId = $player->id->toString();
        $this->bus()->dispatch(new StartImport($importId, $playerId, 'PuzzleTrackerExport.csv', strlen($content)));
        self::getContainer()->get(Filesystem::class)->write(ImportFileStorage::objectKey($playerId, $importId, DataImportFileKind::Csv), $content);
        $this->bus()->dispatch(new ConfirmImportUploaded($importId, $playerId));
        $this->workImportsQueue();

        return $importId;
    }

    /**
     * The import as it was read before the export was known: nothing made of "Folder", every row one and the same.
     *
     * @param list<string> $unseen the columns nothing was made of
     */
    private function asReadBefore(string $importId, string $rowMeaning, array $unseen = ['Folder']): void
    {
        $sheet = $this->sheetOf($importId);
        $json = $this->pairingDatabase()->fetchOne('SELECT mapping FROM data_import_sheet WHERE id = :id', ['id' => $sheet]);
        self::assertIsString($json);
        /** @var array{columns: list<array<string, mixed>>} $mapping */
        $mapping = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $mapping = [...$mapping, 'layout' => null, 'kind' => $rowMeaning === 'owned' ? 'owned' : 'results', 'rowMeaning' => $rowMeaning, 'questions' => []];

        foreach ($mapping['columns'] as $index => $column) {
            if (in_array($column['header'], $unseen, true)) {
                $mapping['columns'][$index]['field'] = null;
                $mapping['columns'][$index]['readyMade'] = null;
            }
        }

        $this->pairingDatabase()->executeStatement(
            "UPDATE data_import_sheet SET mapping = :mapping, value_answers = NULL, mapping_version = mapping_version + 1 WHERE id = :id",
            ['mapping' => json_encode($mapping, JSON_THROW_ON_ERROR), 'id' => $sheet],
        );
        $this->pairingEntityManager()->clear();
        $this->bus()->dispatch(new ParseImportSheet($importId, $sheet, $this->pairingCount('SELECT mapping_version FROM data_import_sheet WHERE id = :id', ['id' => $sheet])));
        $this->workImportsQueue();
        self::assertNull($this->layoutOf($importId));
        self::assertSame($rowMeaning, $this->kindsOf($importId)[0]);
    }

    /**
     * What an "Add" before left on the queue (XP, statistics) is not this test's.
     */
    private function emptyQueue(): void
    {
        $queue = self::getContainer()->get('messenger.transport.imports');
        self::assertInstanceOf(InMemoryTransport::class, $queue);
        $queue->reset();
    }

    private function reread(string $importId): RereadImportOutcome
    {
        $this->emptyQueue();
        $this->pairingEntityManager()->clear();
        $outcome = $this->bus()->dispatch(new RereadImport($importId))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(RereadImportOutcome::class, $outcome);

        return $outcome;
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }

    private function sheetOf(string $importId): string
    {
        $id = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import_sheet WHERE import_id = :id', ['id' => $importId]);
        self::assertIsString($id);

        return $id;
    }

    private function newestImport(Player $player): string
    {
        $id = $this->pairingDatabase()->fetchOne('SELECT id FROM data_import WHERE player_id = :id ORDER BY id DESC LIMIT 1', ['id' => $player->id->toString()]);
        self::assertIsString($id);

        return $id;
    }

    private function layoutOf(string $importId): mixed
    {
        return $this->pairingDatabase()->fetchOne("SELECT mapping ->> 'layout' FROM data_import_sheet WHERE import_id = :id", ['id' => $importId]);
    }

    /**
     * @return list<mixed>
     */
    private function kindsOf(string $importId): array
    {
        return $this->pairingDatabase()->fetchFirstColumn('SELECT kind FROM data_import_row WHERE import_id = :id AND row_number > 1 ORDER BY row_number', ['id' => $importId]);
    }

    private function owned(Player $player): int
    {
        return $this->pairingCount('SELECT COUNT(*) FROM collection_item WHERE player_id = :id', ['id' => $player->id->toString()]);
    }
}
