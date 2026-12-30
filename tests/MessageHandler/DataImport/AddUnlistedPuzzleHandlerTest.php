<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\DataImport;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Exceptions\CopyPhotoUnreadable;
use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNameMissing;
use SpeedPuzzling\Web\Exceptions\UnlistedPuzzleNotFound;
use SpeedPuzzling\Web\Message\AddUnlistedPuzzle;
use SpeedPuzzling\Web\Message\DeleteCopyPhotoObjects;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DeletePlayerStoredFiles;
use SpeedPuzzling\Web\Message\ForgetPicturesOfMatchedPuzzles;
use SpeedPuzzling\Web\Message\RemoveUnlistedPuzzle;
use SpeedPuzzling\Web\MessageHandler\DeleteCopyPhotoObjectsHandler;
use SpeedPuzzling\Web\MessageHandler\DeletePlayerStoredFilesHandler;
use SpeedPuzzling\Web\Query\GetStoredFileReferences;
use SpeedPuzzling\Web\Tests\ExifPhotos;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use SpeedPuzzling\Web\Value\DataImportUndoScope;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedPairingOutcome;
use SpeedPuzzling\Web\Value\Unlisted\UnlistedPuzzleAdded;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * "Only a puzzle", kept for the player alone (docs/features/data-import/unlisted-puzzles.md "Added by hand"): an unlisted
 * puzzle without an import and without a result, with its private picture.
 */
final class AddUnlistedPuzzleHandlerTest extends KernelTestCase
{
    use UnlistedScenario;

    private Connection $database;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->filesystem = self::getContainer()->get(Filesystem::class);
    }

    public function testItIsKeptForThePlayerAloneAndNothingOfItIsInTheCatalogue(): void
    {
        $player = $this->seedPairingPlayer('by-hand')->id->toString();
        $before = $this->catalogue();
        $id = Uuid::uuid7();

        $added = $this->addByHand($id, $player, '  Zq Our Wedding ', 500, ' Zqcustom ');

        self::assertFalse($added->alreadyThere);
        self::assertSame($id->toString(), $added->unlistedPuzzleId);
        $row = $this->row($id);
        self::assertSame(['Zq Our Wedding', 500, 'Zqcustom', $player, null, null], [$row['name'], $row['pieces_count'], $row['brand_text'], $row['player_id'], $row['created_by_import_id'], $row['picture_path']]);
        // No puzzle, no brand, nothing for the moderators
        self::assertSame($before, $this->catalogue());

        // The form sent again: the same answer, nothing twice
        $again = $this->addByHand($id, $player, 'Zq Our Wedding', 500, 'Zqcustom');
        self::assertFalse($again->alreadyThere);
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM unlisted_puzzle WHERE player_id = :player', ['player' => $player]));
    }

    public function testTheSamePuzzleTwiceLeadsToTheOneThatIsThereAndGivesItItsFirstPicture(): void
    {
        $player = $this->seedPairingPlayer('by-hand-twice')->id->toString();
        $first = Uuid::uuid7();
        $this->addByHand($first, $player, 'Zq Our Wedding');

        $second = $this->addByHand(Uuid::uuid7(), $player, 'zq our wedding', photo: true);
        self::assertTrue($second->alreadyThere);
        self::assertSame($first->toString(), $second->unlistedPuzzleId);
        $picture = $this->row($first)['picture_path'];
        self::assertIsString($picture);

        // It has a picture now: a third try does not replace it
        $this->addByHand(Uuid::uuid7(), $player, 'Zq Our Wedding', photo: true);
        self::assertSame($picture, $this->row($first)['picture_path']);
        self::assertSame('Zq Our Wedding', $this->row($first)['name']);
    }

    public function testThePictureIsPrivateKnownToTheCleanUpsAndGoesWithThePuzzle(): void
    {
        $player = $this->seedPairingPlayer('by-hand-picture')->id->toString();
        $id = Uuid::uuid7();
        $this->addByHand($id, $player, 'Zq Our Garden', photo: true);

        $row = $this->row($id);
        $paths = [$row['picture_path'], $row['picture_thumbnail_path']];
        self::assertIsString($paths[0]);
        self::assertIsString($paths[1]);
        self::assertMatchesRegularExpression('~^' . preg_quote(CopyPhotoLimits::directoryOf($player), '~') . '[0-9a-f]{32}\.jpg$~', $paths[0]);
        self::assertTrue($this->filesystem->fileExists($paths[0]));
        self::assertTrue($this->filesystem->fileExists($paths[1]));

        // Every clean-up asks this before it deletes: without it the daily prune would take the picture after a day
        self::assertSame([$paths[0] => true, $paths[1] => true], array_replace(array_flip($paths), self::getContainer()->get(GetStoredFileReferences::class)->referencedAmong([...$paths, 'private/copies/nobody/unknown.jpg'])));

        // Removed: the row now, the files after the commit
        self::assertTrue($this->bus()->dispatch(new RemoveUnlistedPuzzle($id->toString(), $player))->last(HandledStamp::class)?->getResult());
        self::assertFalse($this->database->fetchOne('SELECT 1 FROM unlisted_puzzle WHERE id = :id', ['id' => $id->toString()]));

        $deletes = $this->sent(DeleteCopyPhotoObjects::class);
        self::assertCount(1, $deletes);
        self::assertSame($paths, $deletes[0]->paths);
        self::getContainer()->get(DeleteCopyPhotoObjectsHandler::class)($deletes[0]);
        self::assertFalse($this->filesystem->fileExists($paths[0]));
        self::assertFalse($this->filesystem->fileExists($paths[1]));
    }

    public function testAPictureThatCannotBeReadLeavesNothing(): void
    {
        $player = $this->seedPairingPlayer('by-hand-unreadable')->id->toString();
        $id = Uuid::uuid7();

        try {
            $this->bus()->dispatch(new AddUnlistedPuzzle($id, $player, 'Zq Broken Picture', picture: $this->upload('not a picture')));
            self::fail('A file that is no picture was accepted.');
        } catch (CopyPhotoUnreadable) {
            self::assertFalse($this->database->fetchOne('SELECT 1 FROM unlisted_puzzle WHERE id = :id', ['id' => $id->toString()]));
        }
    }

    public function testNeitherABlankNameNorSomebodyElsesIdIsTaken(): void
    {
        $player = $this->seedPairingPlayer('by-hand-refused')->id->toString();
        $other = $this->seedPairingPlayer('by-hand-other')->id->toString();
        $id = Uuid::uuid7();
        $this->addByHand($id, $other, 'Zq Somebody Elses');

        foreach ([UnlistedPuzzleNameMissing::class => [Uuid::uuid7(), " \u{00A0} "], UnlistedPuzzleNotFound::class => [$id, 'Zq Mine']] as $refusal => [$triedId, $name]) {
            try {
                $this->addByHand($triedId, $player, $name);
                self::fail($refusal . ' was not thrown.');
            } catch (\Throwable $exception) {
                self::assertInstanceOf($refusal, $exception instanceof HandlerFailedException ? $exception->getPrevious() : $exception);
            }
        }

        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM unlisted_puzzle WHERE player_id = :player', ['player' => $player]));
    }

    /**
     * "It is this one" on a puzzle that never held a result: it leaves the list, and the Undo brings it back
     */
    public function testAPuzzleWithoutAResultCanBeMatchedAndTakenBack(): void
    {
        $player = $this->seedPairingPlayer('by-hand-match');
        $brand = $this->seedBrand('Zqmatch');
        $catalogueId = $this->seedCataloguePuzzle('Zq Match Meadow', 500, $brand);
        $id = Uuid::uuid7();
        $this->addByHand($id, $player->id->toString(), 'Zq Match Meadow', 500, 'Zqmatch');

        $outcome = $this->pairUnlisted($player, $id->toString(), $catalogueId);
        self::assertSame(UnlistedPairingOutcome::STARTED, $outcome->status);
        self::assertSame($catalogueId, $this->row($id)['paired_puzzle_id']);
        self::assertSame('finished', $this->pairingNow($outcome->pairingId)['state']);

        // Matched once is matched: there is nothing left to move
        self::assertSame(UnlistedPairingOutcome::NOTHING, $this->pairUnlisted($player, $id->toString(), $catalogueId)->status);

        $this->undoPairing($player, (string) $outcome->pairingId);
        self::assertNull($this->row($id)['paired_puzzle_id']);
    }

    /**
     * While the match can be taken back the picture waits with it; then nobody would ever see it again
     */
    public function testThePictureGoesWhenItsMatchCanNotBeTakenBackAnyMore(): void
    {
        $player = $this->seedPairingPlayer('by-hand-forgotten');
        $catalogueId = $this->seedCataloguePuzzle('Zq Forgotten Fjord', 500, $this->seedBrand('Zqforgotten'));
        $id = Uuid::uuid7();
        $onTheList = Uuid::uuid7();
        $this->addByHand($id, $player->id->toString(), 'Zq Forgotten Fjord', 500, photo: true);
        $this->addByHand($onTheList, $player->id->toString(), 'Zq Kept Fjord', 500, photo: true);
        $files = [$this->row($id)['picture_path'], $this->row($id)['picture_thumbnail_path']];
        self::assertSame(UnlistedPairingOutcome::STARTED, $this->pairUnlisted($player, $id->toString(), $catalogueId)->status);

        self::assertSame(0, $this->forget(), 'The Undo still brings it back');

        $this->database->executeStatement('UPDATE unlisted_puzzle SET paired_at = :then WHERE id = :id', ['then' => TestClock::now()->modify('-31 days')->format('Y-m-d H:i:s'), 'id' => $id->toString()]);
        $this->pairingEntityManager()->clear();
        self::assertSame(1, $this->forget());
        self::assertNull($this->row($id)['picture_path']);
        self::assertNull($this->row($id)['picture_thumbnail_path']);
        self::assertContains($files, array_map(static fn (DeleteCopyPhotoObjects $delete): array => $delete->paths, $this->sent(DeleteCopyPhotoObjects::class)));
        // One that is on the list is not touched
        self::assertIsString($this->row($onTheList)['picture_path']);
        self::assertSame(0, $this->forget());
    }

    public function testThePictureGoesWithTheAccount(): void
    {
        $player = $this->seedPairingPlayer('by-hand-account')->id->toString();
        $id = Uuid::uuid7();
        $this->addByHand($id, $player, 'Zq Account Alley', photo: true);
        $path = $this->row($id)['picture_path'];
        self::assertIsString($path);
        self::assertTrue($this->filesystem->fileExists($path));

        $this->bus()->dispatch(new DeletePlayer($player));
        self::assertFalse($this->database->fetchOne('SELECT 1 FROM unlisted_puzzle WHERE id = :id', ['id' => $id->toString()]));
        $deletes = $this->sent(DeletePlayerStoredFiles::class);
        self::assertCount(1, $deletes);
        self::getContainer()->get(DeletePlayerStoredFilesHandler::class)($deletes[0]);

        self::assertFalse($this->filesystem->fileExists($path));
    }

    /**
     * An import brought a result of it and was taken back: the puzzle the player added by hand stays
     */
    public function testAnImportTakenBackLeavesAPuzzleAddedByHand(): void
    {
        $player = $this->seedPairingPlayer('by-hand-import');
        $this->seedBrand('Zqhand');
        $byHand = Uuid::uuid7();
        $this->addByHand($byHand, $player->id->toString(), 'Zq Hand Harbour', 750, 'Zqhand');

        [$import, $sheet] = $this->importOf($player);
        $this->resultRow($import, $sheet, 'Zq Hand Harbour', 750, 'Zqhand', '2024-01-02', 2000);
        $this->resultRow($import, $sheet, 'Zq Sheet Harbour', 750, 'Zqhand', '2024-01-03', 2100);
        $this->pair($import);
        $this->keepUnlisted($import, $player, 'Zq Hand Harbour', 'Zq Sheet Harbour');
        $this->addAndWork($import, $player);
        // The same puzzle key is one unlisted puzzle, wherever it came from
        self::assertCount(1, $this->unlistedResults($byHand->toString()));
        self::assertSame(2, $this->database->fetchOne('SELECT COUNT(*) FROM unlisted_puzzle WHERE player_id = :player', ['player' => $player->id->toString()]));

        $this->undo($import, $player, DataImportUndoScope::Import);

        self::assertSame([], $this->unlistedResults($byHand->toString()));

        self::assertSame(['Zq Hand Harbour'], $this->database->fetchFirstColumn('SELECT name FROM unlisted_puzzle WHERE player_id = :player', ['player' => $player->id->toString()]));
    }

    private function addByHand(UuidInterface $id, string $playerId, string $name, null|int $pieces = null, null|string $brand = null, bool $photo = false): UnlistedPuzzleAdded
    {
        $added = $this->bus()->dispatch(new AddUnlistedPuzzle($id, $playerId, $name, $pieces, $brand, $photo ? $this->upload(ExifPhotos::png(900, 600, ExifPhotos::iphoneExif())) : null))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(UnlistedPuzzleAdded::class, $added);
        $this->pairingEntityManager()->clear();

        return $added;
    }

    private function forget(): int
    {
        $forgotten = $this->bus()->dispatch(new ForgetPicturesOfMatchedPuzzles())->last(HandledStamp::class)?->getResult();
        self::assertIsInt($forgotten);
        $this->pairingEntityManager()->clear();

        return $forgotten;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function sent(string $class): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $messages = [];

        foreach ($transport->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof $class) {
                $messages[] = $envelope->getMessage();
            }
        }

        return $messages;
    }

    private function upload(string $content): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'own-puzzle');
        file_put_contents($path, $content);

        return new UploadedFile($path, 'picture.png', test: true);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(UuidInterface $id): array
    {
        $row = $this->database->fetchAssociative('SELECT * FROM unlisted_puzzle WHERE id = :id', ['id' => $id->toString()]);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    private function catalogue(): array
    {
        $counts = $this->database->fetchAssociative('SELECT (SELECT COUNT(*) FROM puzzle) AS puzzles, (SELECT COUNT(*) FROM manufacturer) AS brands');
        self::assertIsArray($counts);

        return $counts;
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }
}
