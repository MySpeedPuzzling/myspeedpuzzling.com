<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\DataImport;

use SpeedPuzzling\Web\Entity\DataImport;
use SpeedPuzzling\Web\Entity\DataImportSheet;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\DataImportNotFound;
use SpeedPuzzling\Web\Message\BringImportPhotos;
use SpeedPuzzling\Web\Message\FetchImportPhotos;
use SpeedPuzzling\Web\Message\ReadWaitingImports;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\MessageHandler\FetchImportPhotosHandler;
use SpeedPuzzling\Web\Query\GetImportPhotos;
use SpeedPuzzling\Web\Results\ImportPhotos;
use SpeedPuzzling\Web\Services\DataImport\ImportPhotoFile;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\FixedHostAddresses;
use SpeedPuzzling\Web\Tests\TestDouble\ImportPhotoHttpMock;
use SpeedPuzzling\Web\Value\DataImport\PuzzleTrackerPhoto;
use SpeedPuzzling\Web\Value\DataImportUndoScope;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The photos a Puzzle Tracker file links to (docs/features/data-import/photos.md): only when the player asks, only their own
 * uploads, never on a result that has a photo, never twice.
 */
final class ImportPhotosTest extends KernelTestCase
{
    use UnlistedScenario;

    protected function setUp(): void
    {
        self::bootKernel();
        ImportPhotoHttpMock::reset();
        FixedHostAddresses::reset();
    }

    protected function tearDown(): void
    {
        ImportPhotoHttpMock::reset();
        FixedHostAddresses::reset();
        parent::tearDown();
    }

    public function testThePlayersOwnPhotosComeToTheirResultsOnceAskedFor(): void
    {
        [$player, $import, , $rows] = $this->importWithPhotos('photos', [
            'own' => self::link('own'),
            'port' => str_replace('.com/v0', '.com:443/v0', self::link('port')),
            'catalogue' => 'https://storage.googleapis.com/puzzletracker-96482.appspot.com/puzzle-images/zq.jpg',
            'none' => null,
            'taken' => self::link('taken'),
            'gone' => self::link('gone'),
            'page' => self::link('page'),
            'down' => self::link('down'),
        ]);
        $this->pairingDatabase()->update('puzzle_solving_time', ['finished_puzzle_photo' => 'players/mine.jpg'], ['id' => $this->rowNow($rows['taken'])['solving_time_id']]);
        ImportPhotoHttpMock::answer('gone', 404);
        ImportPhotoHttpMock::answer('page', '<!doctype html><title>No picture</title>');
        // The client's exception quotes the address - nothing of it may get out
        ImportPhotoHttpMock::answer('down', 0);

        // Nothing by itself: five photos are offered, none was asked for
        $this->fetchPhotos($import);
        self::assertSame([], ImportPhotoHttpMock::urls());
        self::assertEquals(new ImportPhotos(false, 5, 0, 0, 0), $this->photosOf($import, $player));
        self::assertEquals(new ImportPhotos(false, 0, 0, 0, 0), $this->photosOf($import, PlayerFixture::PLAYER_ADMIN));

        $async = $this->transport('async');
        $async->reset();
        $this->askForPhotos($import, $player);
        $this->fetchPhotos($import);

        self::assertSame(
            ['own' => 'added', 'port' => 'added', 'catalogue' => null, 'none' => null, 'taken' => 'has_photo', 'gone' => 'gone', 'page' => 'gone', 'down' => 'failed'],
            array_map(fn (string $rowId): mixed => $this->rowNow($rowId)['photo'], $rows),
        );
        self::assertEquals(new ImportPhotos(false, 0, 2, 1, 2), $this->photosOf($import, $player));
        self::assertCount(5, ImportPhotoHttpMock::urls(), 'a result that has a photo is not even asked for');

        foreach (['own', 'port'] as $name) {
            $resultId = $this->rowNow($rows[$name])['solving_time_id'];
            self::assertIsString($resultId);
            self::assertSame(
                sprintf('players/%s/%s-%s.png', $player->id->toString(), $resultId, PuzzleTrackerPhoto::tryFrom(self::link($name))?->token()),
                $this->coverOf($rows[$name]),
            );
        }

        self::assertSame('players/mine.jpg', $this->coverOf($rows['taken']));
        // The achievements once for the whole import, not once per photo
        self::assertSame([$player->id->toString()], $this->badgesAskedFor($async));

        // "Try again" takes up only what did not work
        ImportPhotoHttpMock::reset();
        $this->askForPhotos($import, $player);
        $this->fetchPhotos($import);
        self::assertSame([self::link('down')], ImportPhotoHttpMock::urls());
        self::assertEquals(new ImportPhotos(false, 0, 3, 0, 2), $this->photosOf($import, $player));

        // A photo the player removed does not come back
        $this->pairingDatabase()->update('puzzle_solving_time', ['finished_puzzle_photo' => null], ['id' => $this->rowNow($rows['own'])['solving_time_id']]);
        ImportPhotoHttpMock::reset();
        $this->askForPhotos($import, $player);
        $this->fetchPhotos($import);
        self::assertSame([], ImportPhotoHttpMock::urls());
        self::assertNull($this->coverOf($rows['own']));

        // Undo takes the result back with its photo; added again, the photo comes again
        $this->undo($import, $player, DataImportUndoScope::Import);
        self::assertNull($this->rowNow($rows['own'])['photo']);
        $this->addAndWork($import, $player);
        $this->fetchPhotos($import);
        self::assertSame('added', $this->rowNow($rows['own'])['photo']);
        self::assertNotNull($this->coverOf($rows['own']));
    }

    /**
     * Private, whatever the player's switch for new photos says: years of old photos are not published at once.
     */
    public function testBroughtPhotosArePrivate(): void
    {
        [$player, $import, , $rows] = $this->importWithPhotos('private', ['one' => self::link('one')]);
        $this->pairingDatabase()->update('player', ['show_new_result_photos' => 'true'], ['id' => $player->id->toString()]);
        // An "on" left from photos somebody removed since
        $this->pairingDatabase()->insert('result_media', ['puzzle_solving_time_id' => $this->rowNow($rows['one'])['solving_time_id'], 'photos_public' => 'true', 'updated_at' => '2024-01-01 00:00:00']);
        $this->askForPhotos($import, $player);
        $this->fetchPhotos($import);

        self::assertSame('added', $this->rowNow($rows['one'])['photo']);
        self::assertSame(0, $this->pairingCount('SELECT COUNT(*) FROM result_media WHERE photos_public AND puzzle_solving_time_id = :id', ['id' => $this->rowNow($rows['one'])['solving_time_id']]));
    }

    /**
     * Before a row is added, the result it names is only a hint: the same day, time and piece count - of another puzzle.
     */
    public function testAWaitingRowsPhotoNeverGoesToAResultThatOnlyLooksLikeIt(): void
    {
        $player = $this->seedPairingPlayer('hint');
        $brand = $this->seedBrand('Zqhint');
        $this->seedCataloguePuzzle('Zq Hint Mine', 500, $brand);
        $other = $this->typedResult($player, $this->seedCataloguePuzzle('Zq Hint Other', 500, $brand), '2024-01-01', 5000);
        [$import, $sheet] = $this->importOf($player);
        $rowId = $this->resultRow($import, $sheet, 'Zq Hint Mine', 500, 'Zqhint', '2024-01-01', 5000, ['pictureUrl' => self::link('mine')]);
        $this->pair($import);
        $this->pairingDatabase()->update('data_import_row', ['already_yours_how' => 'profile', 'already_yours_solving_time_id' => $other], ['id' => $rowId]);

        $this->askForPhotos($import, $player);
        $this->fetchPhotos($import);
        self::assertSame([], ImportPhotoHttpMock::urls());
        self::assertFalse($this->photosOf($import, $player)->hasAnything());

        // Added, the photo finds its own result
        $this->addAndWork($import, $player);
        $this->fetchPhotos($import);
        self::assertSame('added', $this->rowNow($rowId)['photo']);
        self::assertNotSame($other, $this->rowNow($rowId)['solving_time_id']);
        self::assertNull($this->pairingDatabase()->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => $other]));
    }

    public function testAResultTheRowWasRecognisedAsGetsThePhotoUnlessItIsAnEvents(): void
    {
        $player = $this->seedPairingPlayer('known');
        $brand = $this->seedBrand('Zqknown');
        $results = [];
        $rows = [];
        $days = ['mine' => '2024-01-01', 'event' => '2024-01-02'];
        $puzzles = array_map(fn (string $name): string => $this->seedCataloguePuzzle('Zq Known ' . $name, 500, $brand), array_combine(array_keys($days), array_keys($days)));
        [$import, $sheet] = $this->importOf($player);

        foreach ($days as $name => $day) {
            $results[$name] = $this->typedResult($player, $puzzles[$name], $day, 5000);
            $rows[$name] = $this->resultRow($import, $sheet, 'Zq Known ' . $name, 500, 'Zqknown', $day, 5000, ['pictureUrl' => self::link($name)]);
        }

        $this->pair($import);
        $this->addAndWork($import, $player);
        $this->pairingDatabase()->update('puzzle_solving_time', ['created_via' => 'event_import'], ['id' => $results['event']]);
        self::assertSame(['already_yours', 'already_yours'], [$this->rowNow($rows['mine'])['state'], $this->rowNow($rows['event'])['state']]);

        $this->askForPhotos($import, $player);
        $this->fetchPhotos($import);
        self::assertSame(['added', null], [$this->rowNow($rows['mine'])['photo'], $this->rowNow($rows['event'])['photo']]);
        self::assertSame([self::link('mine')], ImportPhotoHttpMock::urls());
        self::assertNotNull($this->pairingDatabase()->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => $results['mine']]));
    }

    /**
     * Everything typed by hand long ago: nothing is left to add, the rows wait for ever - the photos come all the same.
     */
    public function testAFileWhoseResultsAreAllThereAlreadyStillBringsItsPhotos(): void
    {
        $player = $this->seedPairingPlayer('typed');
        $puzzle = $this->seedCataloguePuzzle('Zq Typed Before', 500, $this->seedBrand('Zqtyped'));
        $result = $this->typedResult($player, $puzzle, '2024-01-01', 5000);
        [$import, $sheet] = $this->importOf($player);
        $rowId = $this->resultRow($import, $sheet, 'Zq Typed Before', 500, 'Zqtyped', '2024-01-01', 5000, ['pictureUrl' => self::link('typed')]);
        $this->pair($import);
        self::assertSame('waiting', $this->rowNow($rowId)['state']);
        self::assertEquals(new ImportPhotos(false, 1, 0, 0, 0), $this->photosOf($import, $player));

        $this->askForPhotos($import, $player);
        $this->fetchPhotos($import);
        self::assertSame('added', $this->rowNow($rowId)['photo']);
        self::assertNotNull($this->pairingDatabase()->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => $result]));
    }

    public function testPhotosOfAnUnlistedPuzzleComeByThemselvesOnceItIsMatched(): void
    {
        $player = $this->seedPairingPlayer('unl');
        [$import, $sheet] = $this->importOf($player);
        $solved = $this->resultRow($import, $sheet, 'Zq Unl Solved', 500, 'Zqunlp', '2024-01-01', 5000, ['pictureUrl' => self::link('solved')]);
        $owned = $this->ownedRow($import, $sheet, 'Zq Unl Owned', 500, 'Zqunlp', ['pictureUrl' => self::link('owned')]);
        $this->pair($import);
        $this->keepUnlisted($import, $player, 'Zq Unl Solved', 'Zq Unl Owned');
        $this->addAndWork($import, $player);
        $this->askForPhotos($import, $player);
        $this->fetchPhotos($import);
        self::assertSame([], ImportPhotoHttpMock::urls());
        // Said, not hidden: they wait for their puzzles
        self::assertEquals(new ImportPhotos(false, 0, 0, 0, 0, 2), $this->photosOf($import, $player));

        $brand = $this->seedBrand('Zqunlp');
        $puzzles = ['Zq Unl Solved' => $this->seedCataloguePuzzle('Zq Unl Solved', 500, $brand), 'Zq Unl Owned' => $this->seedCataloguePuzzle('Zq Unl Owned', 500, $brand)];

        foreach ($puzzles as $name => $puzzleId) {
            $this->pairUnlisted($player, $this->unlistedPuzzle($player, $name)['id'], $puzzleId);
        }

        self::assertEquals(new ImportPhotos(true, 2, 0, 0, 0), $this->photosOf($import, $player));
        $this->pairingDatabase()->executeStatement("UPDATE data_import SET photos_alive_at = photos_alive_at - INTERVAL '20 minutes' WHERE id = :id", ['id' => $import->id->toString()]);
        self::assertSame(1, $this->photoTurnsQueuedBySafetyNet($import->id->toString()));
        $this->fetchPhotos($import);
        self::assertSame(['added', 'added'], [$this->rowNow($solved)['photo'], $this->rowNow($owned)['photo']]);
        self::assertSame(1, $this->pairingCount('SELECT COUNT(*) FROM copy_photo JOIN collection_item item ON item.id = copy_photo.collection_item_id WHERE item.puzzle_id = :id', ['id' => $puzzles['Zq Unl Owned']]));
    }

    /**
     * Added before the sheet was read as Puzzle Tracker's export: such a row is never parsed again, its link is in the cell only.
     */
    public function testARowAddedBeforeItsLinkWasReadGetsItsPhotoFromTheCell(): void
    {
        [$player, $import, , $rows] = $this->importWithPhotos('cell', ['own' => null, 'catalogue' => null, 'read' => 'https://storage.googleapis.com/puzzletracker-96482.appspot.com/puzzle-images/zq.jpg']);

        foreach (['own' => self::link('own'), 'catalogue' => 'https://storage.googleapis.com/puzzletracker-96482.appspot.com/puzzle-images/zq.jpg', 'read' => self::link('not-this')] as $name => $link) {
            $this->pairingDatabase()->update('data_import_row', ['cells' => json_encode(['2' => ['k' => 'text', 'v' => 'Zq'], '8' => ['k' => 'text', 'v' => $link]], JSON_THROW_ON_ERROR)], ['id' => $rows[$name]]);
        }

        $before = $this->rowNow($rows['own']);
        self::assertEquals(new ImportPhotos(false, 1, 0, 0, 0), $this->photosOf($import, $player));

        $this->askForPhotos($import, $player);
        $this->fetchPhotos($import);

        self::assertSame([self::link('own')], ImportPhotoHttpMock::urls());
        self::assertNotNull($this->coverOf($rows['own']));
        // Nothing else of the row moves: its keys and what it made are what "never twice" and Undo stand on
        self::assertSame([...$before, 'photo' => 'added'], $this->rowNow($rows['own']));
    }

    /**
     * A solve without a day stays unlisted when its puzzle is matched - the card must not ask to match it again.
     */
    public function testAPhotoOfAMatchedPuzzleIsNotSaidToWaitForAMatch(): void
    {
        $player = $this->seedPairingPlayer('matched');
        [$import, $sheet] = $this->importOf($player);
        $this->resultRow($import, $sheet, 'Zq Matched', 500, 'Zqmatchedp', '2024-01-01', 5000, ['pictureUrl' => self::link('matched')]);
        $this->pair($import);
        $this->keepUnlisted($import, $player, 'Zq Matched');
        $this->addAndWork($import, $player);
        self::assertSame(1, $this->photosOf($import, $player)->forMatch);

        $this->pairingDatabase()->update('unlisted_puzzle', ['paired_puzzle_id' => $this->seedCataloguePuzzle('Zq Matched', 500)], ['id' => $this->unlistedPuzzle($player, 'Zq Matched')['id']]);
        self::assertSame(0, $this->photosOf($import, $player)->forMatch);
    }

    public function testAPuzzleThePlayerOnlyOwnsGetsItAsAPhotoOfTheirCopy(): void
    {
        $player = $this->seedPairingPlayer('owned');
        $this->seedCataloguePuzzle('Zq Owned Only', 500, $this->seedBrand('Zqowned'));
        [$import, $sheet] = $this->importOf($player);
        $rowId = $this->ownedRow($import, $sheet, 'Zq Owned Only', 500, 'Zqowned', ['pictureUrl' => self::link('owned')]);
        $this->pair($import);
        $this->addAndWork($import, $player);
        self::assertEquals(new ImportPhotos(false, 1, 0, 0, 0), $this->photosOf($import, $player));

        foreach ([1, 2] as $press) {
            $this->askForPhotos($import, $player);
            $this->fetchPhotos($import);
            self::assertSame('added', $this->rowNow($rowId)['photo']);
            self::assertSame(1, $this->pairingCount('SELECT COUNT(*) FROM copy_photo WHERE collection_item_id = :id', ['id' => $this->rowNow($rowId)['collection_item_id']]), 'press ' . $press);
        }
    }

    /**
     * A turn that died with a photo (a picture too large for the worker): the row is given up, the rest go on.
     */
    public function testAPhotoItsTurnDiedWithIsGivenUpAndTheRestGoOn(): void
    {
        [$player, $import, , $rows] = $this->importWithPhotos('died', ['first' => self::link('first'), 'second' => self::link('second')]);
        $this->askForPhotos($import, $player);
        $this->pairingDatabase()->update('data_import_row', ['photo' => 'trying'], ['id' => $rows['first']]);
        self::assertEquals(new ImportPhotos(true, 2, 0, 0, 0), $this->photosOf($import, $player));

        $this->fetchPhotos($import);

        self::assertSame(['failed', 'added'], [$this->rowNow($rows['first'])['photo'], $this->rowNow($rows['second'])['photo']]);
        self::assertSame([self::link('second')], ImportPhotoHttpMock::urls());
    }

    public function testMoreThanATurnsPhotosComeInTurns(): void
    {
        $links = [];

        for ($number = 1; $number <= 23; $number++) {
            $links['p' . $number] = self::link('turn-' . $number);
        }

        [$player, $import] = $this->importWithPhotos('turns', $links);
        $this->askForPhotos($import, $player);
        self::assertGreaterThan(1, $this->fetchPhotos($import));
        self::assertEquals(new ImportPhotos(false, 0, 23, 0, 0), $this->photosOf($import, $player));
        self::assertCount(23, ImportPhotoHttpMock::urls());
    }

    /**
     * The link is the key to the photo: with stack traces that keep arguments, no frame of ours may hold it.
     */
    public function testNoStackTraceHoldsTheLink(): void
    {
        foreach ([[FetchImportPhotosHandler::class, 'bring', 0], [ImportPhotoFile::class, 'fetchTo', 0], [PuzzleTrackerPhoto::class, 'tryFrom', 0]] as [$class, $method, $position]) {
            $parameter = new \ReflectionMethod($class, $method)->getParameters()[$position];
            self::assertCount(1, $parameter->getAttributes(\SensitiveParameter::class), $class . '::' . $method);
        }
    }

    public function testPhotosOfRowsAddedLaterComeByThemselves(): void
    {
        [$player, $import, $sheet] = $this->importWithPhotos('later', ['first' => self::link('first')]);
        $this->askForPhotos($import, $player);
        $this->fetchPhotos($import);

        $this->seedCataloguePuzzle('Zq later second', 500, $this->seedBrand('Zqlater2'));
        $second = $this->resultRow($import, $sheet, 'Zq later second', 500, 'Zqlater2', '2024-02-02', 5000, ['pictureUrl' => self::link('second')]);
        $this->pair($import);
        $imports = $this->transport('imports');
        $imports->reset();
        $this->addAndWork($import, $player);

        self::assertCount(1, array_filter($imports->getSent(), static fn ($envelope): bool => $envelope->getMessage() instanceof FetchImportPhotos));
        $this->fetchPhotos($import);
        self::assertSame('added', $this->rowNow($second)['photo']);
    }

    public function testALostTurnIsQueuedAgainAfterAQuarterOfAnHour(): void
    {
        [$player, $import] = $this->importWithPhotos('lost', ['first' => self::link('first')]);
        $this->askForPhotos($import, $player);
        $importId = $import->id->toString();

        self::assertSame(0, $this->photoTurnsQueuedBySafetyNet($importId));
        $this->pairingDatabase()->executeStatement("UPDATE data_import SET photos_alive_at = photos_alive_at - INTERVAL '20 minutes' WHERE id = :id", ['id' => $importId]);
        self::assertSame(1, $this->photoTurnsQueuedBySafetyNet($importId));
        self::assertSame(0, $this->photoTurnsQueuedBySafetyNet($importId), 'queued already: not again on the next run');

        $this->fetchPhotos($import);
        $this->pairingDatabase()->executeStatement("UPDATE data_import SET photos_alive_at = photos_alive_at - INTERVAL '20 minutes' WHERE id = :id", ['id' => $importId]);
        self::assertSame(0, $this->photoTurnsQueuedBySafetyNet($importId), 'nothing is left to bring');
    }

    public function testAnAddressInsideOurNetworkIsNeverAsked(): void
    {
        [$player, $import, , $rows] = $this->importWithPhotos('inside', ['first' => self::link('first')]);
        FixedHostAddresses::resolve(PuzzleTrackerPhoto::HOST, [FixedHostAddresses::PUBLIC_ADDRESS, '10.0.0.5']);

        $this->askForPhotos($import, $player);
        $this->fetchPhotos($import);

        self::assertSame([], ImportPhotoHttpMock::urls());
        self::assertSame('failed', $this->rowNow($rows['first'])['photo']);
    }

    public function testSomebodyElseCannotAskForThem(): void
    {
        [, $import] = $this->importWithPhotos('other', ['first' => self::link('first')]);

        try {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new BringImportPhotos($import->id->toString(), PlayerFixture::PLAYER_ADMIN));
            self::fail('Another player\'s import must not be found.');
        } catch (DataImportNotFound) {
            // A 404 on the page
        }

        $this->fetchPhotos($import);
        self::assertSame([], ImportPhotoHttpMock::urls());
    }

    private static function link(string $name): string
    {
        return 'https://firebasestorage.googleapis.com/v0/b/puzzletracker-96482.appspot.com/o/user%2FzqMadeUpPlayer01%2Fimage%2F' . $name . '?alt=media&token=made-up-' . $name;
    }

    /**
     * An import whose rows are on the profile already.
     *
     * @param array<string, null|string> $links
     *
     * @return array{Player, DataImport, DataImportSheet, array<string, string>}
     */
    private function importWithPhotos(string $suffix, array $links): array
    {
        $player = $this->seedPairingPlayer($suffix);
        $brand = $this->seedBrand('Zq' . $suffix);
        [$import, $sheet] = $this->importOf($player);
        $rows = [];
        $day = 0;

        foreach ($links as $name => $link) {
            $day++;
            $this->seedCataloguePuzzle('Zq ' . $suffix . ' ' . $name, 500, $brand);
            $rows[$name] = $this->resultRow($import, $sheet, 'Zq ' . $suffix . ' ' . $name, 500, 'Zq' . $suffix, sprintf('2024-01-%02d', $day), 5000 + $day * 60, $link === null ? [] : ['pictureUrl' => $link]);
        }

        $this->pair($import);
        $this->addAndWork($import, $player);

        foreach ($rows as $rowId) {
            self::assertNotNull($this->rowNow($rowId)['solving_time_id']);
        }

        return [$player, $import, $sheet, $rows];
    }

    private function askForPhotos(DataImport $import, Player $player): void
    {
        $this->pairingEntityManager()->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new BringImportPhotos($import->id->toString(), $player->id->toString()));
    }

    /** The `imports` worker's turns - answers how many there were */
    private function fetchPhotos(DataImport $import): int
    {
        $turns = 0;
        $imports = $this->transport('imports');

        do {
            $turns++;
            $imports->reset();
            $this->pairingEntityManager()->clear();
            (self::getContainer()->get(FetchImportPhotosHandler::class))(new FetchImportPhotos($import->id->toString()));
            $again = array_filter($imports->getSent(), static fn ($envelope): bool => $envelope->getMessage() instanceof FetchImportPhotos) !== [];
        } while ($again);

        return $turns;
    }

    private function photosOf(DataImport $import, Player|string $player): ImportPhotos
    {
        return self::getContainer()->get(GetImportPhotos::class)->ofImport($import->id->toString(), is_string($player) ? $player : $player->id->toString());
    }

    private function coverOf(string $rowId): mixed
    {
        return $this->pairingDatabase()->fetchOne('SELECT finished_puzzle_photo FROM puzzle_solving_time WHERE id = :id', ['id' => $this->rowNow($rowId)['solving_time_id']]);
    }

    private function photoTurnsQueuedBySafetyNet(string $importId): int
    {
        $imports = $this->transport('imports');
        $imports->reset();
        // The tests move the time in the database: what is in memory is not what a new run would read
        $this->pairingEntityManager()->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ReadWaitingImports());

        return count(array_filter($imports->getSent(), static function ($envelope) use ($importId): bool {
            $message = $envelope->getMessage();

            return $message instanceof FetchImportPhotos && $message->importId === $importId;
        }));
    }

    /**
     * @return list<string>
     */
    private function badgesAskedFor(InMemoryTransport $async): array
    {
        $players = [];

        foreach ($async->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof RecalculateBadgesForPlayer) {
                $players[] = $message->playerId;
            }
        }

        return $players;
    }

    private function transport(string $name): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.' . $name);
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
