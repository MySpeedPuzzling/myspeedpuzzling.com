<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use League\Flysystem\Filesystem;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\LinkEanToPuzzle;
use SpeedPuzzling\Web\Component\MultiscanTray;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Services\PhotoStash\PhotoStash;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * docs/features/multiscan/README.md - the tray as the member sees it: PLAYER_WITH_STRIPE owns
 * PUZZLE_300 (library), lends PUZZLE_2000 to PLAYER_REGULAR and PUZZLE_1500_01 to "Jane Doe",
 * borrows PUZZLE_1500_02; PUZZLE_6000 is nobody's; PUZZLE_4000/5000 share one code; PUZZLE_9000 has none.
 *
 * @phpstan-import-type TrayRow from MultiscanTray
 */
final class MultiscanTrayTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use QueryCountAssertions;

    /**
     * @param array<string, mixed> $data
     */
    private function tray(KernelBrowser $client, string $playerId = PlayerFixture::PLAYER_WITH_STRIPE, array $data = []): TestLiveComponent
    {
        TestingLogin::asPlayer($client, $playerId);
        $component = $this->createLiveComponent('MultiscanTray', $data, $client);
        $component->setRouteLocale('en');

        return $component;
    }

    public function testScanResolvesAPuzzleWithItsStatusChip(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_300]);
        $html = $tray->render()->toString();

        self::assertStringContainsString('Puzzle 11', $html);
        self::assertStringContainsString('In your library', $html);
        self::assertStringContainsString('data-multiscan-notice="found"', $html);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_2000]);
        $html = $tray->render()->toString();
        self::assertStringContainsString('Lent to ' . PlayerFixture::PLAYER_REGULAR_NAME, $html);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $html = $tray->render()->toString();
        self::assertStringContainsString('Not in your library', $html);
        self::assertCount(3, self::rows($tray));
    }

    public function testDuplicatesNeverEnterTheTray(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $html = $tray->render()->toString();

        self::assertStringContainsString('data-multiscan-notice="duplicate"', $html);
        self::assertStringContainsString('data-multiscan-notice-name="Puzzle 18"', $html);
        self::assertCount(1, self::rows($tray));

        // Same code with a leading zero (UPC-style read) is the same puzzle
        $tray->call('scan', ['ean' => '0' . PuzzleFixture::EAN_PUZZLE_6000]);
        self::assertStringContainsString('data-multiscan-notice="duplicate"', $tray->render()->toString());
        self::assertSame([PuzzleFixture::EAN_PUZZLE_6000], array_column(self::rows($tray), 'ean'));
    }

    public function testInvalidCodeIsReportedNotAdded(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => '4005556123456']);
        $html = $tray->render()->toString();

        self::assertStringContainsString('data-multiscan-notice="invalid"', $html);
        self::assertCount(0, self::rows($tray));
    }

    public function testASharedCodeAsksWhichPuzzleItIs(): void
    {
        $client = self::createClient();
        // PLAYER_ADMIN owns neither PUZZLE_4000 nor PUZZLE_5000
        $tray = $this->tray($client, PlayerFixture::PLAYER_ADMIN);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_SHARED_4000_5000]);
        $html = $tray->render()->toString();

        self::assertStringContainsString('data-multiscan-notice="ambiguous"', $html);
        self::assertStringContainsString('2 puzzles share the code', $html);
        self::assertSame('ambiguous', self::rows($tray)[0]['state']);
        self::assertStringContainsString('Choose action', $html, 'an unresolved row never counts, so nothing is suggested');

        $tray->call('choose', ['row' => self::rows($tray)[0]['key'], 'puzzleId' => PuzzleFixture::PUZZLE_5000]);
        $html = $tray->render()->toString();
        self::assertSame(PuzzleFixture::PUZZLE_5000, self::rows($tray)[0]['puzzleId']);
        self::assertStringContainsString('Add 1', $html);
        self::assertStringContainsString('Suggested', $html, 'a puzzle not in the library suggests adding it');
    }

    public function testSharedCodeScannedAgainAddsTheNextPuzzleUntilAllAreIn(): void
    {
        $client = self::createClient();
        // A multipack: PUZZLE_4000 and PUZZLE_5000 carry one code, PLAYER_ADMIN owns neither
        $tray = $this->tray($client, PlayerFixture::PLAYER_ADMIN);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_SHARED_4000_5000]);
        $tray->call('choose', ['row' => self::rows($tray)[0]['key'], 'puzzleId' => PuzzleFixture::PUZZLE_5000]);
        self::assertStringContainsString(
            'data-multiscan-open-eans="' . PuzzleFixture::EAN_SHARED_4000_5000 . '"',
            $tray->render()->toString(),
            'the browser must let a repeat scan of this code through',
        );

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_SHARED_4000_5000]);
        $rows = self::rows($tray);
        self::assertCount(2, $rows);
        self::assertSame(['resolved', PuzzleFixture::PUZZLE_4000], [$rows[1]['state'], $rows[1]['puzzleId']], 'the one puzzle left goes straight in');
        self::assertNotSame($rows[0]['key'], $rows[1]['key']);
        $html = $tray->render()->toString();
        self::assertStringContainsString('data-multiscan-notice="found"', $html);
        self::assertStringContainsString('data-multiscan-notice-row="' . $rows[1]['key'] . '"', $html);
        self::assertStringContainsString('data-multiscan-open-eans=""', $html, 'both puzzles are in');
        self::assertStringContainsString('Add 2', $html);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_SHARED_4000_5000]);
        self::assertCount(2, self::rows($tray));
        self::assertStringContainsString('data-multiscan-notice="duplicate"', $tray->render()->toString());
    }

    public function testSharedCodeScannedAgainWhileItsRowStillAsksIsADuplicate(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client, PlayerFixture::PLAYER_ADMIN);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_SHARED_4000_5000]);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_SHARED_4000_5000]);

        self::assertCount(1, self::rows($tray));
        self::assertStringContainsString('data-multiscan-notice="duplicate"', $tray->render()->toString());
    }

    public function testRowsOfASharedCodeAreRemovedAndReopenedOneByOne(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client, PlayerFixture::PLAYER_ADMIN);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_SHARED_4000_5000]);
        $tray->call('choose', ['row' => self::rows($tray)[0]['key'], 'puzzleId' => PuzzleFixture::PUZZLE_5000]);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_SHARED_4000_5000]);
        [$first, $second] = self::rows($tray);

        // The other puzzle is held by the other row: nothing to change to
        $tray->call('reopen', ['row' => $second['key']]);
        self::assertSame('resolved', self::rows($tray)[1]['state']);

        $tray->call('remove', ['row' => $first['key']]);
        self::assertSame([PuzzleFixture::PUZZLE_4000], array_column(self::rows($tray), 'puzzleId'));

        // Now both puzzles are free for it again
        $tray->call('reopen', ['row' => $second['key']]);
        self::assertSame('ambiguous', self::rows($tray)[0]['state']);
        self::assertStringContainsString('2 puzzles share the code', $tray->render()->toString());

        $tray->call('choose', ['row' => $second['key'], 'puzzleId' => PuzzleFixture::PUZZLE_5000]);
        self::assertSame([PuzzleFixture::PUZZLE_5000], array_column(self::rows($tray), 'puzzleId'));
    }

    public function testAmbiguousRowOffersOnlyThePuzzlesNoOtherRowHoldsAndRefusesATakenOne(): void
    {
        $client = self::createClient();
        $shared = [PuzzleFixture::PUZZLE_4000, PuzzleFixture::PUZZLE_5000];
        $tray = $this->tray($client, PlayerFixture::PLAYER_ADMIN, ['rows' => [
            ['key' => 'asking', 'ean' => PuzzleFixture::EAN_SHARED_4000_5000, 'puzzleId' => null, 'state' => 'ambiguous', 'candidateIds' => $shared],
            ['key' => 'holding', 'ean' => PuzzleFixture::EAN_SHARED_4000_5000, 'puzzleId' => PuzzleFixture::PUZZLE_4000, 'state' => 'resolved', 'candidateIds' => $shared],
        ]]);

        $html = $tray->render()->toString();
        self::assertStringContainsString('data-live-puzzle-id-param="' . PuzzleFixture::PUZZLE_5000 . '"', $html);
        self::assertStringNotContainsString('data-live-puzzle-id-param="' . PuzzleFixture::PUZZLE_4000 . '"', $html, 'the puzzle the other row holds is not offered');

        // A click from a page that still showed it: refused, the row keeps asking for the one left
        $tray->call('choose', ['row' => 'asking', 'puzzleId' => PuzzleFixture::PUZZLE_4000]);
        self::assertSame(['ambiguous', 'resolved'], array_column(self::rows($tray), 'state'));
        self::assertStringContainsString('data-multiscan-notice="duplicate"', $tray->render()->toString());

        $tray->call('choose', ['row' => 'asking', 'puzzleId' => PuzzleFixture::PUZZLE_5000]);
        self::assertSame([PuzzleFixture::PUZZLE_5000, PuzzleFixture::PUZZLE_4000], array_column(self::rows($tray), 'puzzleId'));
    }

    public function testRowsWithoutKeysFromAPageRenderedBeforeTheyExistedStillWork(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client, PlayerFixture::PLAYER_ADMIN, ['rows' => [
            ['ean' => PuzzleFixture::EAN_PUZZLE_6000, 'puzzleId' => PuzzleFixture::PUZZLE_6000, 'state' => 'resolved', 'candidateIds' => []],
        ]]);

        $tray->call('remove', ['row' => PuzzleFixture::EAN_PUZZLE_6000]);

        self::assertSame([], self::rows($tray));
    }

    public function testASharedCodeAsksAlsoWithOneOfThemInTheLibraryAndOffersThatOneFirst(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            'INSERT INTO collection_item (id, collection_id, player_id, puzzle_id, comment, added_at) VALUES (gen_random_uuid(), NULL, :player, :puzzle, NULL, ' . TestClock::SQL_NOW . ')',
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'puzzle' => PuzzleFixture::PUZZLE_5000],
        );

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_SHARED_4000_5000]);

        // The other one may be in the same box - picking silently would lose it
        self::assertSame('ambiguous', self::rows($tray)[0]['state']);
        $row = self::component($tray)->trayRows()[0];
        self::assertSame([PuzzleFixture::PUZZLE_5000, PuzzleFixture::PUZZLE_4000], array_map(static fn (PuzzleOverview $c): string => $c->puzzleId, $row->candidates));
        self::assertCount(1, $tray->render()->crawler()->filter('[data-testid="multiscan-candidate-owned"]'));
    }

    public function testUnknownCodeOpensTheResolveSheetWithTheBrandDetected(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_UNKNOWN]);
        $html = $tray->render()->toString();

        self::assertStringContainsString('data-multiscan-notice="unknown"', $html);
        self::assertStringContainsString('data-multiscan-sheet-open="1"', $html);
        self::assertStringContainsString('looks like a Ravensburger code', $html);
        self::assertStringContainsString('Puzzle not found', $html);
        self::assertSame('unknown', self::rows($tray)[0]['state']);

        // Skip keeps the row in the unresolved section, the camera resumes
        $tray->call('closeResolve');
        $html = $tray->render()->toString();
        self::assertStringContainsString('data-multiscan-sheet-open="0"', $html);
        self::assertStringContainsString('Not resolved yet <span class="part-count">1</span>', $html);
        self::assertStringContainsString('data-multiscan-unknown-count="1"', $html);
    }

    public function testAnotherPlayersPickIsOfferedAndSaysSo(): void
    {
        $client = self::createClient();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::EAN_UNKNOWN, proposeOnly: true),
        );
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_UNKNOWN]);
        $offered = $tray->render()->crawler()->filter('[data-testid="multiscan-scan-suggestions"] button');
        self::assertCount(1, $offered);
        self::assertSame(PuzzleFixture::PUZZLE_9000, $offered->attr('data-live-puzzle-id-param'));
        self::assertStringContainsString('Picked by another player', $offered->text());

        $tray->call('link', ['puzzleId' => PuzzleFixture::PUZZLE_9000]);
        self::assertSame(PuzzleFixture::PUZZLE_9000, self::rows($tray)[0]['puzzleId']);
    }

    public function testCatalogueSearchLinksTheCodeAndResolvesTheRow(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_UNKNOWN]);
        $tray->set('resolveQuery', 'Puzzle 19');
        $html = $tray->render()->toString();
        self::assertStringContainsString('data-live-puzzle-id-param="' . PuzzleFixture::PUZZLE_9000 . '"', $html);

        $tray->call('link', ['puzzleId' => PuzzleFixture::PUZZLE_9000]);
        $html = $tray->render()->toString();

        self::assertStringContainsString('data-multiscan-notice="linked"', $html);
        self::assertSame(PuzzleFixture::PUZZLE_9000, self::rows($tray)[0]['puzzleId']);
        self::assertStringContainsString('data-multiscan-sheet-open="0"', $html);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        self::assertSame(PuzzleFixture::EAN_UNKNOWN, $database->fetchOne('SELECT ean FROM puzzle WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_9000]));
    }

    public function testQuickAddCreatesThePuzzleAndResolvesTheRow(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_UNKNOWN]);
        $tray->call('toggleQuickAdd');
        $form = $tray->render()->crawler();
        self::assertSame('Everybody will see it: it goes into the puzzle database.', $form->filter('#' . $form->filter('#multiscan-new-name')->attr('aria-describedby'))->text());
        $tray->call('createPuzzle');
        $html = $tray->render()->toString();
        self::assertStringContainsString('Name, pieces and brand are needed.', $html);

        $tray->set('newName', 'Scanned box');
        $tray->set('newPiecesCount', '1000');
        $tray->call('createPuzzle', files: ['photo' => self::boxPhoto()]);
        $html = $tray->render()->toString();

        self::assertStringContainsString('data-multiscan-notice="created"', $html);
        self::assertSame('resolved', self::rows($tray)[0]['state']);
        self::assertStringContainsString('Scanned box', $html);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $row = $database->fetchAssociative('SELECT name, approved, ean, manufacturer_id, image FROM puzzle WHERE id = :id', ['id' => self::rows($tray)[0]['puzzleId']]);
        self::assertIsArray($row);
        self::assertSame('Scanned box', $row['name']);
        self::assertFalse($row['approved']);
        self::assertSame(PuzzleFixture::EAN_UNKNOWN, $row['ean']);
        self::assertSame('018d0002-0000-0000-0000-000000000001', $row['manufacturer_id'], 'brand prefilled from the EAN prefix');
        self::assertNotNull($row['image'], 'a new puzzle always carries its box photo');
    }

    public function testQuickAddTakesTheBoxPhotoUploadedInTheBackground(): void
    {
        $client = self::createClient();
        // The uploaded photo lives in the in-memory storage of the test kernel
        $client->disableReboot();
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_UNKNOWN]);
        $tray->call('toggleQuickAdd');
        $tray->set('newName', 'Background box');
        $tray->set('newPiecesCount', '1000');

        // What the browser did when the photo was taken (docs/features/photo-uploads/README.md)
        $photo = (string) file_get_contents(self::boxPhoto()->getPathname());
        $stash = self::getContainer()->get(PhotoStash::class);
        $token = $stash->reserve(PlayerFixture::PLAYER_WITH_STRIPE, 'box.jpg', 'image/jpeg', strlen($photo));
        self::assertNotNull($token);
        self::getContainer()->get(Filesystem::class)->write($stash->objectKey(PlayerFixture::PLAYER_WITH_STRIPE, $token), $photo);

        // Another player's token is no photo
        $theirs = $stash->reserve(PlayerFixture::PLAYER_REGULAR, 'box.jpg', 'image/jpeg', strlen($photo));
        self::assertNotNull($theirs);
        self::getContainer()->get(Filesystem::class)->write($stash->objectKey(PlayerFixture::PLAYER_REGULAR, $theirs), $photo);
        $tray->call('createPuzzle', ['photoToken' => $theirs]);
        self::assertStringContainsString('Take a photo of the box first', $tray->render()->toString());

        $tray->call('createPuzzle', ['photoToken' => $token]);

        self::assertStringContainsString('data-multiscan-notice="created"', $tray->render()->toString());

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $image = $database->fetchOne('SELECT image FROM puzzle WHERE id = :id', ['id' => self::rows($tray)[0]['puzzleId']]);
        self::assertIsString($image, 'the new puzzle carries the uploaded box photo');
    }

    public function testQuickAddTypedBrandIsAnExistingBrandEvenAnotherPlayersUnapprovedOne(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        // "Unknown Brand" is unapproved and PLAYER_REGULAR's - typed over the brand the EAN prefix picked
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_UNKNOWN]);
        $tray->call('toggleQuickAdd');
        $tray->set('newName', 'Scanned box');
        $tray->set('newPiecesCount', '1000');
        $tray->set('newBrandName', '  unknown   BRAND ');
        $tray->call('createPuzzle', files: ['photo' => self::boxPhoto()]);

        self::assertSame('resolved', self::rows($tray)[0]['state']);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        self::assertSame(
            ManufacturerFixture::MANUFACTURER_UNAPPROVED,
            $database->fetchOne('SELECT manufacturer_id FROM puzzle WHERE id = :id', ['id' => self::rows($tray)[0]['puzzleId']]),
        );
    }

    public function testQuickAddRefusesANewPuzzleWithoutAPhotoAndKeepsEverything(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_UNKNOWN]);
        self::assertStringContainsString('This barcode is not in the puzzle database yet', $tray->render()->toString());
        $tray->call('toggleQuickAdd');
        $tray->set('newName', 'Scanned box');
        $tray->set('newPiecesCount', '1000');
        $tray->call('createPuzzle');
        $html = $tray->render()->toString();

        self::assertStringNotContainsString('This barcode is not in the puzzle database yet', $html, 'how it goes on is said while searching, the form needs the room');
        self::assertStringContainsString('Take a photo of the box first', $html);
        self::assertSame(PuzzleFixture::EAN_UNKNOWN, self::component($tray)->resolvingEan);
        self::assertTrue(self::component($tray)->quickAddOpen);
        self::assertSame('Scanned box', self::component($tray)->newName, 'what was typed stays');
        self::assertCount(2, self::rows($tray), 'the scanned pile stays');
        self::assertSame(0, $this->puzzlesNamed('Scanned box'));

        // Not an image at all
        $notAPhoto = tempnam(sys_get_temp_dir(), 'not_a_photo_');
        file_put_contents($notAPhoto, 'plain text');
        $tray->call('createPuzzle', files: ['photo' => new UploadedFile($notAPhoto, 'box.txt', 'text/plain', null, true)]);

        self::assertStringContainsString('This file is not a usable photo', $tray->render()->toString());
        self::assertCount(2, self::rows($tray));
        self::assertSame(0, $this->puzzlesNamed('Scanned box'));
    }

    /**
     * The brand the barcode belongs to stands in its field with the logo before the list of brands is there: coming later, the logo
     * would push the name aside
     */
    public function testTheBrandOfTheBarcodeHasItsLogoAtOnce(): void
    {
        $client = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE manufacturer SET logo = :logo WHERE id = :id',
            ['logo' => 'brands/made-up.png', 'id' => ManufacturerFixture::MANUFACTURER_TREFL],
        );
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => '5900511999877']);
        $tray->call('toggleQuickAdd');
        $brand = $tray->render()->crawler()->filter('select[id^="multiscan-new-brand-"]');
        $option = $brand->filter('option[selected]');

        self::assertSame(ManufacturerFixture::MANUFACTURER_TREFL, $option->attr('value'));
        self::assertStringContainsString('made-up', (string) $option->attr('data-data'));
        self::assertStringContainsString('%count% puzzles', (string) $brand->attr('data-multiscan-picker-count-value'));
    }

    public function testRetryAfterALostAnswerUsesThePuzzleAlreadyCreated(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        // The first attempt went through: the member created it under that id
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle SET added_by_user_id = :playerId WHERE id = :puzzleId',
            ['playerId' => PlayerFixture::PLAYER_WITH_STRIPE, 'puzzleId' => PuzzleFixture::PUZZLE_9000],
        );

        // The sheet comes back (after a reload) with the id the first attempt created the puzzle under
        $tray->call('restore', ['state' => (string) json_encode([
            'rows' => [['ean' => PuzzleFixture::EAN_UNKNOWN, 'puzzleId' => null]],
            'sheet' => [
                'ean' => PuzzleFixture::EAN_UNKNOWN,
                'quickAddOpen' => true,
                'quickAddId' => PuzzleFixture::PUZZLE_9000,
                'name' => 'Scanned box',
                'pieces' => '1000',
            ],
        ])]);
        self::assertSame(PuzzleFixture::EAN_UNKNOWN, self::component($tray)->resolvingEan);

        $tray->call('createPuzzle', files: ['photo' => self::boxPhoto()]);

        self::assertSame('resolved', self::rows($tray)[0]['state']);
        self::assertSame(PuzzleFixture::PUZZLE_9000, self::rows($tray)[0]['puzzleId']);
        self::assertSame(0, $this->puzzlesNamed('Scanned box'), 'no second puzzle');
    }

    public function testARestoredSheetNeverTakesOverSomebodyElsesPuzzle(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        // The id comes from the browser: one of another player's puzzles (a secret one would show in the tray)
        $tray->call('restore', ['state' => (string) json_encode([
            'rows' => [['ean' => PuzzleFixture::EAN_UNKNOWN, 'puzzleId' => null]],
            'sheet' => [
                'ean' => PuzzleFixture::EAN_UNKNOWN,
                'quickAddOpen' => true,
                'quickAddId' => PuzzleFixture::PUZZLE_9000,
                'name' => 'Scanned box',
                'pieces' => '1000',
            ],
        ])]);
        self::assertNotSame(PuzzleFixture::PUZZLE_9000, self::component($tray)->quickAddId);

        $tray->call('createPuzzle', files: ['photo' => self::boxPhoto()]);

        self::assertSame('resolved', self::rows($tray)[0]['state']);
        self::assertNotSame(PuzzleFixture::PUZZLE_9000, self::rows($tray)[0]['puzzleId']);
        self::assertSame(1, $this->puzzlesNamed('Scanned box'), 'a puzzle of its own');
    }

    public function testRestoreRebuildsTheTrayFromTheCodesAlone(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('restore', ['state' => (string) json_encode([
            'rows' => [
                ['ean' => PuzzleFixture::EAN_PUZZLE_6000, 'puzzleId' => PuzzleFixture::PUZZLE_9000], // not its puzzle, but one the player may see: kept (linked through "Not this one?")
                ['ean' => PuzzleFixture::EAN_SHARED_4000_5000, 'puzzleId' => PuzzleFixture::PUZZLE_5000], // picked among two: kept
                ['ean' => PuzzleFixture::EAN_UNKNOWN, 'puzzleId' => null],
                ['ean' => 'not-a-code', 'puzzleId' => null],
            ],
            'action' => 'add_to_wishlist',
        ])]);

        $rows = self::rows($tray);
        self::assertCount(3, $rows);
        self::assertSame(['resolved', PuzzleFixture::PUZZLE_9000], [$rows[0]['state'], $rows[0]['puzzleId']]);
        self::assertSame([], $rows[0]['candidateIds']);
        self::assertSame(['resolved', PuzzleFixture::PUZZLE_5000], [$rows[1]['state'], $rows[1]['puzzleId']]);
        self::assertSame('unknown', $rows[2]['state']);
        self::assertSame('add_to_wishlist', self::component($tray)->action);
        self::assertStringContainsString('data-multiscan-notice="restored"', $tray->render()->toString());

        // Never on top of a tray that already has rows
        $tray->call('restore', ['state' => (string) json_encode(['rows' => [['ean' => PuzzleFixture::EAN_PUZZLE_300]]])]);
        self::assertCount(3, self::rows($tray));
    }

    public function testRestoreBringsBackEveryPuzzleOfASharedCode(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client, PlayerFixture::PLAYER_ADMIN);

        $tray->call('restore', ['state' => (string) json_encode([
            'rows' => [
                ['ean' => PuzzleFixture::EAN_SHARED_4000_5000, 'puzzleId' => PuzzleFixture::PUZZLE_5000],
                ['ean' => PuzzleFixture::EAN_SHARED_4000_5000, 'puzzleId' => PuzzleFixture::PUZZLE_4000],
                ['ean' => PuzzleFixture::EAN_SHARED_4000_5000, 'puzzleId' => PuzzleFixture::PUZZLE_4000], // twice: once
                ['ean' => PuzzleFixture::EAN_SHARED_4000_5000, 'puzzleId' => null], // no pick next to rows of the code: dropped
            ],
        ])]);

        $rows = self::rows($tray);
        self::assertSame([PuzzleFixture::PUZZLE_5000, PuzzleFixture::PUZZLE_4000], array_column($rows, 'puzzleId'));
        self::assertSame(['resolved', 'resolved'], array_column($rows, 'state'));
        self::assertCount(2, array_unique(array_column($rows, 'key')));
    }

    public function testRestoreNeverBringsASecretPuzzleIntoTheTray(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "UPDATE puzzle SET approved = false, hide_until = " . TestClock::SQL_NOW . " + INTERVAL '30 days' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_9000],
        );

        $tray->call('restore', ['state' => (string) json_encode([
            'rows' => [['ean' => PuzzleFixture::EAN_PUZZLE_6000, 'puzzleId' => PuzzleFixture::PUZZLE_9000]],
        ])]);

        // The id came from the browser: the code's own puzzle instead
        self::assertSame([PuzzleFixture::PUZZLE_6000], array_column(self::rows($tray), 'puzzleId'));
    }

    public function testNotThisOneLinksAnotherPuzzleAndProposesTheSharedCode(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $key = self::rows($tray)[0]['key'];

        $tray->call('reopen', ['row' => $key]);
        $html = $tray->render()->toString();
        self::assertStringContainsString('Find the right puzzle', $html);
        self::assertStringContainsString('data-multiscan-sheet-open="1"', $html);
        self::assertSame([PuzzleFixture::PUZZLE_6000], self::component($tray)->rejectedIds);

        // Cancel keeps the match
        $tray->call('closeResolve');
        self::assertSame(['resolved', PuzzleFixture::PUZZLE_6000], [self::rows($tray)[0]['state'], self::rows($tray)[0]['puzzleId']]);

        $tray->call('reopen', ['row' => $key]);
        $tray->set('resolveQuery', 'Puzzle 18');
        $html = $tray->render()->toString();
        self::assertStringNotContainsString('data-live-puzzle-id-param="' . PuzzleFixture::PUZZLE_6000 . '"', $html, 'the puzzle ruled out is never offered');

        // The ruled-out puzzle cannot be linked; another one is used at once, its code only proposed
        $tray->call('link', ['puzzleId' => PuzzleFixture::PUZZLE_6000]);
        self::assertSame(PuzzleFixture::PUZZLE_6000, self::rows($tray)[0]['puzzleId']);

        $tray->call('link', ['puzzleId' => PuzzleFixture::PUZZLE_9000]);
        $html = $tray->render()->toString();

        self::assertStringContainsString('data-multiscan-notice="linked"', $html);
        self::assertSame([['key' => $key, 'ean' => PuzzleFixture::EAN_PUZZLE_6000, 'puzzleId' => PuzzleFixture::PUZZLE_9000, 'state' => 'resolved', 'candidateIds' => [], 'boxId' => null, 'boxIds' => [], 'undecided' => false, 'foundIds' => []]], self::rows($tray));
        self::assertStringContainsString('data-multiscan-sheet-open="0"', $html);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        self::assertNull($database->fetchOne('SELECT ean FROM puzzle WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_9000]), 'a shared code waits for a moderator');
        self::assertSame(
            [['status' => 'pending', 'proposed_ean' => PuzzleFixture::EAN_PUZZLE_6000]],
            $database->fetchAllAssociative('SELECT status, proposed_ean FROM puzzle_change_request WHERE puzzle_id = :id', ['id' => PuzzleFixture::PUZZLE_9000]),
        );
    }

    public function testNotThisOneAddsANewPuzzleSharingTheCode(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $tray->call('reopen', ['row' => self::rows($tray)[0]['key']]);

        // What was searched for is the new puzzle's name
        $tray->set('resolveQuery', 'Mountain lake at dawn');
        $tray->call('toggleQuickAdd');
        self::assertSame('Mountain lake at dawn', self::component($tray)->newName);

        $tray->set('newPiecesCount', '1000');
        $tray->set('newBrand', ManufacturerFixture::MANUFACTURER_RAVENSBURGER);
        $tray->call('createPuzzle', files: ['photo' => self::boxPhoto()]);
        $html = $tray->render()->toString();

        self::assertStringContainsString('data-multiscan-notice="created"', $html);
        $newId = self::rows($tray)[0]['puzzleId'];
        self::assertNotSame(PuzzleFixture::PUZZLE_6000, $newId);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        self::assertSame(PuzzleFixture::EAN_PUZZLE_6000, $database->fetchOne('SELECT ean FROM puzzle WHERE id = :id', ['id' => $newId]));

        // The next scan of the code asks which of the two it is
        $other = $this->tray($client, PlayerFixture::PLAYER_ADMIN);
        $other->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        self::assertSame('ambiguous', self::rows($other)[0]['state']);
    }

    public function testNoneOfTheseOnASharedCodeFindsAThirdPuzzle(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client, PlayerFixture::PLAYER_ADMIN);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_SHARED_4000_5000]);
        $html = $tray->render()->toString();
        self::assertStringContainsString('data-testid="multiscan-none-of-these"', $html);

        $tray->call('noneOfThese', ['row' => self::rows($tray)[0]['key']]);
        self::assertEqualsCanonicalizing([PuzzleFixture::PUZZLE_4000, PuzzleFixture::PUZZLE_5000], self::component($tray)->rejectedIds);

        $tray->call('link', ['puzzleId' => PuzzleFixture::PUZZLE_9000]);
        self::assertSame(['resolved', PuzzleFixture::PUZZLE_9000, []], [self::rows($tray)[0]['state'], self::rows($tray)[0]['puzzleId'], self::rows($tray)[0]['candidateIds']]);
    }

    public function testAFullTrayDropsTheOldestRowAnApplyTookAndNeverAnOpenOne(): void
    {
        $client = self::createClient();
        $rows = [['key' => 'done-1', 'ean' => PuzzleFixture::EAN_PUZZLE_2000, 'puzzleId' => PuzzleFixture::PUZZLE_2000, 'state' => 'resolved', 'candidateIds' => []]];

        for ($i = 1; $i < MultiscanTray::MAX_ROWS; $i++) {
            $rows[] = ['key' => 'open-' . $i, 'ean' => sprintf('2000000%06d', $i), 'puzzleId' => null, 'state' => 'unknown', 'candidateIds' => []];
        }

        // Nothing applied: full
        $tray = $this->tray($client, data: ['rows' => $rows]);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        self::assertStringContainsString('data-multiscan-notice="full"', $tray->render()->toString());
        self::assertCount(MultiscanTray::MAX_ROWS, self::rows($tray));

        // The applied row makes room
        $tray = $this->tray($client, data: ['rows' => $rows, 'doneKeys' => ['done-1']]);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $keptRows = self::rows($tray);

        self::assertCount(MultiscanTray::MAX_ROWS, $keptRows);
        self::assertNotContains('done-1', array_column($keptRows, 'key'));
        self::assertSame(PuzzleFixture::PUZZLE_6000, $keptRows[MultiscanTray::MAX_ROWS - 1]['puzzleId']);
        self::assertSame([], self::component($tray)->doneKeys);
    }

    public function testAFullTrayKeepsItsDoneRowsWhenTheScanAddsNothing(): void
    {
        $client = self::createClient();
        $shared = [PuzzleFixture::PUZZLE_4000, PuzzleFixture::PUZZLE_5000];
        $rows = [
            ['key' => 'done-4000', 'ean' => PuzzleFixture::EAN_SHARED_4000_5000, 'puzzleId' => PuzzleFixture::PUZZLE_4000, 'state' => 'resolved', 'candidateIds' => $shared],
            ['key' => 'done-5000', 'ean' => PuzzleFixture::EAN_SHARED_4000_5000, 'puzzleId' => PuzzleFixture::PUZZLE_5000, 'state' => 'resolved', 'candidateIds' => $shared],
        ];

        for ($i = 2; $i < MultiscanTray::MAX_ROWS; $i++) {
            $rows[] = ['key' => 'open-' . $i, 'ean' => sprintf('2000000%06d', $i), 'puzzleId' => null, 'state' => 'unknown', 'candidateIds' => []];
        }

        $tray = $this->tray($client, PlayerFixture::PLAYER_ADMIN, ['rows' => $rows, 'doneKeys' => ['done-4000', 'done-5000']]);

        // Every puzzle of the code is in already: a duplicate, and no done row is given up for it
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_SHARED_4000_5000]);

        self::assertStringContainsString('data-multiscan-notice="duplicate"', $tray->render()->toString());
        self::assertCount(MultiscanTray::MAX_ROWS, self::rows($tray));
        self::assertSame(['done-4000', 'done-5000'], self::component($tray)->doneKeys);

        // A done row sent back to its chooser is no longer done - "Clear done" and a full tray never take it
        $tray->call('remove', ['row' => 'done-4000']);
        $tray->call('reopen', ['row' => 'done-5000']);
        $tray->render();

        self::assertSame('ambiguous', self::rows($tray)[0]['state']);
        self::assertSame([], self::component($tray)->doneKeys);
    }

    public function testApplyMarksRowsDoneClearDoneKeepsTheRestAndClearAllAsksFirst(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_300]); // already in the library: done too
        $tray->call('closeResolve');
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_UNKNOWN]);
        $tray->call('closeResolve');
        $tray->set('action', 'add_to_library');
        $tray->call('apply');

        self::assertCount(2, self::component($tray)->doneKeys);
        self::assertStringContainsString('Clear done <span class="part-count">2</span>', $tray->render()->toString());

        $tray->call('clearDone');
        self::assertSame(['unknown'], array_column(self::rows($tray), 'state'), 'what still waits stays');

        // One tap only asks
        $tray->call('askClear');
        $html = $tray->render()->toString();
        self::assertStringContainsString('data-testid="multiscan-clear-confirm"', $html);
        self::assertCount(1, self::rows($tray));

        $tray->call('cancelClear');
        self::assertStringNotContainsString('data-testid="multiscan-clear-confirm"', $tray->render()->toString());

        $tray->call('askClear');
        $tray->call('clear');
        self::assertSame([], self::rows($tray));
    }

    public function testRestoreBringsBackDoneRowsAndAnOpenNotThisOneSheet(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('restore', ['state' => (string) json_encode([
            'rows' => [
                ['ean' => PuzzleFixture::EAN_PUZZLE_300, 'puzzleId' => PuzzleFixture::PUZZLE_300, 'done' => true],
                ['ean' => PuzzleFixture::EAN_PUZZLE_6000, 'puzzleId' => PuzzleFixture::PUZZLE_6000, 'done' => false],
            ],
            'sheet' => [
                'ean' => PuzzleFixture::EAN_PUZZLE_6000,
                'quickAddOpen' => true,
                'name' => 'Typed before the camera',
                'rejected' => [PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_9000], // not a puzzle of the code: dropped
                'rowPuzzleId' => PuzzleFixture::PUZZLE_6000,
            ],
        ])]);

        $component = self::component($tray);
        $rows = self::rows($tray);
        self::assertSame([$rows[0]['key']], $component->doneKeys);
        self::assertSame($rows[1]['key'], $component->resolvingRow);
        self::assertSame([PuzzleFixture::PUZZLE_6000], $component->rejectedIds);
        self::assertSame('Typed before the camera', $component->newName);
    }

    private static function component(TestLiveComponent $tray): MultiscanTray
    {
        $component = $tray->component();
        assert($component instanceof MultiscanTray);

        return $component;
    }

    private static function boxPhoto(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'box_photo_') . '.jpg';
        $image = imagecreatetruecolor(20, 20);
        assert($image !== false);
        imagejpeg($image, $path);

        return new UploadedFile($path, 'box.jpg', 'image/jpeg', null, true);
    }

    private function puzzlesNamed(string $name): int
    {
        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $count = $database->fetchOne('SELECT COUNT(*) FROM puzzle WHERE name = :name', ['name' => $name]);
        assert(is_int($count));

        return $count;
    }

    public function testApplyLendsEligibleRowsKeepsTheRestAndShowsARecap(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_300]);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_2000]); // already lent → skipped
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_UNKNOWN]);
        $tray->call('closeResolve');

        $tray->set('action', 'lend');
        $html = $tray->render()->toString();
        self::assertStringContainsString('already lent to ' . PlayerFixture::PLAYER_REGULAR_NAME, $html);
        self::assertStringContainsString('Lend 2', $html);

        $tray->call('apply');
        $html = $tray->render()->toString();
        self::assertStringContainsString('Tell us who', $html);

        $tray->set('person', '#' . self::playerCode(PlayerFixture::PLAYER_WITH_FAVORITES));
        $tray->call('apply');
        $html = $tray->render()->toString();

        // The lent one blocks: named first, nothing applied until "Skip and continue"
        self::assertStringContainsString('Only 2 of 3 puzzles can go ahead', $html);
        self::assertStringContainsString('Skip one and continue', $html);
        $tray->call('applySkippingBlocked');
        $html = $tray->render()->toString();

        self::assertStringContainsString('2 puzzles lent to ' . PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $html);
        self::assertStringContainsString('Puzzle 18', $html);
        self::assertStringContainsString('Puzzle 11', $html);

        // The pile stays for the next action; the lent rows now say so
        $rows = self::rows($tray);
        self::assertCount(4, $rows);
        self::assertStringContainsString('Lent to ' . PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $html);
        self::assertStringContainsString('Lend 0', $html, 'nothing left to lend');

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $holders = $database->fetchFirstColumn(
            'SELECT current_holder_player_id FROM lent_puzzle WHERE owner_player_id = :owner AND puzzle_id IN (:a, :b)',
            ['owner' => PlayerFixture::PLAYER_WITH_STRIPE, 'a' => PuzzleFixture::PUZZLE_6000, 'b' => PuzzleFixture::PUZZLE_300],
        );
        self::assertSame([PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_WITH_FAVORITES], $holders);
    }

    public function testReturnClosesOwnedAndHeldLendsAndNamesThePeople(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client, data: ['presetAction' => 'return']);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_2000]);   // lent to John
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_1500_02]); // borrowed from John
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);    // not lent → skipped
        $html = $tray->render()->toString();

        self::assertStringContainsString('not lent or borrowed', $html);
        self::assertStringContainsString('Close 2', $html);

        // One of the two loans has a note, which goes with it: another button, one that asks
        $button = $tray->render()->crawler()->filter('#multiscan-apply-asks.multiscan-apply');
        self::assertSame('Mark 2 puzzles as returned? 1 of these loans has a note, the note is deleted. This can\'t be undone.', $button->attr('data-turbo-confirm'));
        self::assertNotNull($button->attr('onclick'));

        $tray->call('apply');
        self::assertStringContainsString('Only 2 of 3 puzzles can go ahead', $tray->render()->toString(), 'the one not lent blocks');
        $tray->call('cancelSkips');
        self::assertStringNotContainsString('can go ahead', $tray->render()->toString());

        $tray->call('apply');
        $tray->call('applySkippingBlocked');
        $html = $tray->render()->toString();

        self::assertStringContainsString('2 lends closed', $html);
        self::assertCount(3, self::rows($tray), 'rows stay in the pile after an action');
        self::assertStringContainsString('Mark 0 returned', $html, 'nothing left to close');
        self::assertNull($tray->render()->crawler()->filter('#multiscan-apply.multiscan-apply')->attr('data-turbo-confirm'), 'nor anything to lose');
    }

    public function testAddToACollectionFromTheEntryPoint(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client, data: ['presetAction' => 'add_to_library', 'presetCollectionId' => CollectionFixture::COLLECTION_STRIPE_TREFL]);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $tray->call('apply');
        $html = $tray->render()->toString();

        self::assertStringContainsString('One puzzle added to your library', $html);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        self::assertSame('1', $database->fetchOne(
            'SELECT count(*)::text FROM collection_item WHERE player_id = :p AND puzzle_id = :z AND collection_id = :c',
            ['p' => PlayerFixture::PLAYER_WITH_STRIPE, 'z' => PuzzleFixture::PUZZLE_6000, 'c' => CollectionFixture::COLLECTION_STRIPE_TREFL],
        ));
    }

    public function testMoveTakesEachPuzzleOutOfTheCollectionItIsIn(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        // PUZZLE_300 is in "My Ravensburger Collection", PUZZLE_6000 in none of the player's collections
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_300]);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $tray->set('action', 'move_to_collection');
        $tray->set('collectionId', CollectionFixture::COLLECTION_STRIPE_TREFL);
        $html = $tray->render()->toString();

        self::assertStringNotContainsString('multiscan-source-collection', $html, 'Move has no "from" field');
        self::assertStringContainsString('Move 1', $html);
        self::assertStringContainsString('My Ravensburger Collection → My Trefl Collection', $html);
        self::assertStringContainsString('not in any of your collections', $html);

        $tray->call('apply');
        $tray->call('applySkippingBlocked');
        $html = $tray->render()->toString();
        self::assertStringContainsString('One puzzle moved to My Trefl Collection.', $html);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        self::assertSame(
            [CollectionFixture::COLLECTION_STRIPE_TREFL],
            $database->fetchFirstColumn(
                'SELECT collection_id::text FROM collection_item WHERE player_id = :p AND puzzle_id = :z AND collection_id IN (:public, :trefl)',
                ['p' => PlayerFixture::PLAYER_WITH_STRIPE, 'z' => PuzzleFixture::PUZZLE_300, 'public' => CollectionFixture::COLLECTION_PUBLIC, 'trefl' => CollectionFixture::COLLECTION_STRIPE_TREFL],
            ),
        );
    }

    public function testMoveFromACollectionPageNeverInheritsTheTarget(): void
    {
        $client = self::createClient();

        // Opened from "My Ravensburger Collection" (PUZZLE_300 is in it): Add's target is that collection
        $tray = $this->tray($client, data: ['context' => CollectionFixture::COLLECTION_PUBLIC]);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_300]);
        $component = $tray->component();
        assert($component instanceof MultiscanTray);
        self::assertSame(CollectionFixture::COLLECTION_PUBLIC, $component->collectionId);

        // Move: no target until the player chooses one - not the page's collection, not the system collection
        $tray->set('action', 'move_to_collection');
        $component = $tray->component();
        assert($component instanceof MultiscanTray);
        self::assertSame(MultiscanTray::NO_TARGET, $component->collectionId);
        $crawler = $tray->render()->crawler();
        self::assertCount(1, $crawler->filter('.multiscan-apply[disabled]'));
        self::assertStringContainsString('Choose where to move them', $crawler->filter('.multiscan-move-target-required')->text());
        self::assertSame('Choose a collection', $crawler->filter('#multiscan-collection option[selected]')->text());
        self::assertStringContainsString('My Ravensburger Collection → …', $tray->render()->toString());

        // Applying anyway changes nothing
        $tray->call('apply');
        self::assertStringContainsString('Choose the collection to move them to.', $tray->render()->toString());

        // Back on Add: Add's default (the page's collection) again
        $tray->set('action', 'add_to_library');
        $component = $tray->component();
        assert($component instanceof MultiscanTray);
        self::assertSame(CollectionFixture::COLLECTION_PUBLIC, $component->collectionId);

        // Move again, and the player picks a target: the row reads A → B and Apply is on
        $tray->set('action', 'move_to_collection');
        $tray->set('collectionId', CollectionFixture::COLLECTION_STRIPE_TREFL);
        $crawler = $tray->render()->crawler();
        self::assertCount(0, $crawler->filter('.multiscan-apply[disabled]'));
        self::assertCount(0, $crawler->filter('.multiscan-move-target-required'));
        self::assertStringContainsString('My Ravensburger Collection → My Trefl Collection', $tray->render()->toString());

        // A target the player chose survives switching actions
        $tray->set('action', 'add_to_library');
        $tray->set('action', 'move_to_collection');
        $component = $tray->component();
        assert($component instanceof MultiscanTray);
        self::assertSame(CollectionFixture::COLLECTION_STRIPE_TREFL, $component->collectionId);

        // ?action=move from the collection's page: starts without a target as well
        $tray = $this->tray($client, data: ['context' => CollectionFixture::COLLECTION_PUBLIC, 'presetAction' => 'move_to_collection']);
        $component = $tray->component();
        assert($component instanceof MultiscanTray);
        self::assertSame(MultiscanTray::NO_TARGET, $component->collectionId);
    }

    public function testSuggestionFollowsTheScannedPuzzlesAndThePage(): void
    {
        $client = self::createClient();

        // Opened from a collection page: nothing scanned yet = no guess; a puzzle not in it suggests adding it there
        $tray = $this->tray($client, data: ['context' => CollectionFixture::COLLECTION_STRIPE_TREFL]);
        self::assertSame('Choose action', self::actionToggle($tray));

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_300]);
        self::assertSame('Add to library Suggested', self::actionToggle($tray));
        $component = $tray->component();
        assert($component instanceof MultiscanTray);
        self::assertSame(CollectionFixture::COLLECTION_STRIPE_TREFL, $component->collectionId);
        self::assertSame('', $component->action, 'a suggestion is not a pick');

        // Every scanned puzzle lent out or borrowed: return them
        $tray = $this->tray($client);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_2000]);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_1500_02]);
        self::assertSame('Returned / give back Suggested', self::actionToggle($tray));

        // Everything already in the library and no page: no guess, Apply off
        $tray = $this->tray($client);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_300]);
        self::assertSame('Choose action', self::actionToggle($tray));
        self::assertCount(1, $tray->render()->crawler()->filter('.multiscan-apply[disabled]'));

        // The wishlist page
        $tray = $this->tray($client, data: ['hint' => 'wishlist']);
        self::assertSame('Wishlist Suggested', self::actionToggle($tray));

        // A picked action stays, whatever is scanned
        $tray = $this->tray($client);
        $tray->set('action', 'lend');
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        self::assertSame('Lend to…', self::actionToggle($tray));
    }

    private static function actionToggle(TestLiveComponent $tray): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $tray->render()->crawler()->filter('.multiscan-action-toggle')->text()));
    }

    public function testAlreadyThereIsSkippedQuietlyAndCountedInTheRecap(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client, data: ['context' => CollectionFixture::COLLECTION_PUBLIC]);

        // PUZZLE_300 is already in "My Ravensburger Collection", PUZZLE_6000 is not
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_300]);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $tray->call('apply');
        $html = $tray->render()->toString();

        self::assertStringNotContainsString('can go ahead', $html, 'no question for a puzzle already there');
        self::assertStringContainsString('One puzzle added to your library.', $html);
        self::assertStringContainsString('One was already there.', $html);
    }

    /**
     * "to" and "from" beside a box say too little to somebody who hears the page: the label goes on with what is asked
     */
    public function testTheBarsShortWordsSayToAScreenReaderWhatIsAsked(): void
    {
        $tray = $this->tray(self::createClient());
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);

        $names = [
            'move_to_collection' => ['multiscan-collection', 'to: Collection'],
            'remove_from_collection' => ['multiscan-source-collection', 'from: Collection'],
            'lend' => ['multiscan-person', "to: Borrower's player code or name"],
            'borrow' => ['multiscan-person', "from: Owner's player code or name"],
        ];

        foreach ($names as $action => [$field, $name]) {
            $tray->set('action', $action);
            self::assertSame($name, $tray->render()->crawler()->filter('label[for="' . $field . '"]')->text(), $action);
        }
    }

    public function testMarkAsSolvedSkipsSolvedPuzzlesQuietlyAndTakesTheSharedDate(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        // PUZZLE_6000 is nobody's, PUZZLE_2000 the member solved already (TIME_27)
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_2000]);

        $sheet = $tray->render()->crawler()->filter('#multiscan-action-sheet');
        self::assertCount(1, $sheet->filter('#multiscan-action-mark_solved'), 'Mark as solved is in the action sheet');
        self::assertStringContainsString('Mark as solved (no time)', $sheet->text());

        $tray->set('action', 'mark_solved');
        $html = $tray->render()->toString();
        self::assertStringContainsString('already solved', $html);
        self::assertStringContainsString('Mark 1', $html);
        self::assertStringContainsString('data-testid="multiscan-solved-year"', $html, 'the bar asks "when"');

        // Not in the future (the test clock stands on 2026-10-14) - nothing is written
        $tray->set('solvedYear', '2026');
        $tray->set('solvedMonth', '12');
        $tray->call('apply');
        self::assertStringContainsString('This date is in the future.', $tray->render()->toString());
        self::assertSame([], $this->bulkResultsOf(PuzzleFixture::PUZZLE_6000));

        $tray->set('solvedYear', '2020');
        $tray->set('solvedMonth', '5');
        $tray->call('apply');
        $html = $tray->render()->toString();

        self::assertStringNotContainsString('can go ahead', $html, 'a puzzle already solved is no question');
        self::assertStringContainsString('One puzzle marked as solved.', $html);
        self::assertStringContainsString('One was already solved.', $html);
        self::assertSame([['finished_at' => '2020-05-01 00:00:00', 'finished_at_precision' => 'month', 'seconds_to_solve' => null]], $this->bulkResultsOf(PuzzleFixture::PUZZLE_6000));
        self::assertSame(0, self::number(self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT COUNT(*) FROM puzzle_solving_time WHERE puzzle_id = :puzzle AND created_via = 'bulk'",
            ['puzzle' => PuzzleFixture::PUZZLE_2000],
        )));
        self::assertCount(2, self::rows($tray), 'rows stay in the pile after an action');
        self::assertStringContainsString('Mark 0', $html, 'nothing left to mark');
    }

    /**
     * Neither a time zone nor a country: at the test clock's noon it is already the 15th in the far east
     */
    public function testMarkAsSolvedTakesTodayOfAPlayerWhoMayBeFarEast(): void
    {
        $client = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET timezone = NULL, country = NULL WHERE id = :player', ['player' => PlayerFixture::PLAYER_WITH_STRIPE]);
        $tray = $this->tray($client, data: ['presetAction' => 'mark_solved']);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $tray->set('solvedYear', '2026');
        $tray->set('solvedMonth', '10');
        $tray->set('solvedDay', '16');
        $tray->call('apply');
        self::assertSame([], $this->bulkResultsOf(PuzzleFixture::PUZZLE_6000), 'a day that has not begun anywhere');

        $tray->set('solvedDay', '15');
        $tray->call('apply');
        self::assertSame([['finished_at' => '2026-10-15 00:00:00', 'finished_at_precision' => null, 'seconds_to_solve' => null]], $this->bulkResultsOf(PuzzleFixture::PUZZLE_6000));
    }

    public function testMarkAsSolvedWithoutADateLeavesTheMonthAndDayOut(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client, data: ['presetAction' => 'mark_solved']);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        // A month picked, then the year emptied: the month select is off, so the month is not taken either
        $tray->set('solvedYear', '2020');
        $tray->set('solvedMonth', '5');
        $tray->set('solvedYear', '');
        $tray->call('apply');

        self::assertSame([['finished_at' => null, 'finished_at_precision' => null, 'seconds_to_solve' => null]], $this->bulkResultsOf(PuzzleFixture::PUZZLE_6000));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function bulkResultsOf(string $puzzleId): array
    {
        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);

        return $database->fetchAllAssociative(
            "SELECT finished_at, finished_at_precision, seconds_to_solve FROM puzzle_solving_time WHERE player_id = :player AND puzzle_id = :puzzle AND created_via = 'bulk'",
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'puzzle' => $puzzleId],
        );
    }

    public function testRemoveFromTheCollectionTheScanWasStartedFrom(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client, data: ['presetAction' => 'remove_from_collection', 'presetSourceCollectionId' => CollectionFixture::COLLECTION_PUBLIC]);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_300]);
        $tray->call('apply');
        $html = $tray->render()->toString();

        self::assertStringContainsString('One puzzle removed from My Ravensburger Collection.', $html);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        self::assertSame('0', $database->fetchOne(
            'SELECT count(*)::text FROM collection_item WHERE player_id = :p AND puzzle_id = :z AND collection_id = :c',
            ['p' => PlayerFixture::PLAYER_WITH_STRIPE, 'z' => PuzzleFixture::PUZZLE_300, 'c' => CollectionFixture::COLLECTION_PUBLIC],
        ));
    }

    public function testForeignSourceCollectionPresetIsIgnored(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client, data: ['presetAction' => 'remove_from_collection', 'presetSourceCollectionId' => CollectionFixture::COLLECTION_PRIVATE]);

        $component = $tray->component();
        assert($component instanceof MultiscanTray);
        self::assertSame('', $component->sourceCollectionId);
    }

    public function testForeignCollectionPresetIsIgnored(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client, data: ['presetAction' => 'add_to_library', 'presetCollectionId' => CollectionFixture::COLLECTION_PRIVATE]);

        $component = $tray->component();
        assert($component instanceof MultiscanTray);
        self::assertSame('__system_collection__', $component->collectionId);
    }

    public function testNonMemberCannotScan(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client, PlayerFixture::PLAYER_REGULAR);

        $this->expectException(AccessDeniedHttpException::class);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
    }

    /**
     * @return list<TrayRow>
     */
    private static function rows(TestLiveComponent $tray): array
    {
        $component = $tray->component();
        assert($component instanceof MultiscanTray);

        return $component->rows;
    }

    public function testPersonPickerSuggestsThePeopleLentToAndBorrowedFromThenFavourites(): void
    {
        $client = self::createClient();
        // PLAYER_WITH_STRIPE lent to John Doe (PLAYER_REGULAR), "Jane Doe", PLAYER_WITH_FAVORITES; borrowed from John Doe
        $tray = $this->tray($client, data: ['presetAction' => 'lend']);
        $html = $tray->render()->toString();

        self::assertStringContainsString('People you lend to and borrow from', $html);
        self::assertStringContainsString('<option value="Jane Doe"', $html, 'a name without an account is offered as plain text');
        self::assertStringContainsString('<option value="#PLAYER1"', $html, 'a registered borrower is offered by code');
        self::assertStringContainsString('data-controller="multiscan-picker"', $html);
        self::assertStringContainsString('data-multiscan-picker-mode-value="person"', $html);
        self::assertStringContainsString('/en/player-search-autocomplete/?format=co-puzzler', $html);

        $regularPosition = strpos($html, '<option value="#PLAYER1"');
        $janePosition = strpos($html, '<option value="Jane Doe"');
        self::assertNotFalse($regularPosition);
        self::assertNotFalse($janePosition);
    }

    public function testLendPickedAfterTheScanBringsThePickerWithItsPeople(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $before = $tray->render()->toString();

        // The picker is inside data-live-ignore: one that was in the page before would keep its options of before
        self::assertStringNotContainsString('id="multiscan-person"', $before);

        $tray->set('action', 'lend');
        $lend = $tray->render()->toString();

        self::assertStringContainsString('id="multiscan-person"', $lend);
        self::assertStringContainsString('<option value="Jane Doe"', $lend);

        // Somebody picked, then another action looked at: the field stays in the page, with the name in it
        $tray->set('person', 'Jane Doe');
        $tray->set('action', 'add_to_library');

        self::assertStringContainsString('id="multiscan-person"', $tray->render()->toString());
    }

    public function testApplyCreatesACollectionTypedIntoThePicker(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $tray->set('collectionId', 'Scanned pile');
        $tray->call('apply');
        $html = $tray->render()->toString();

        self::assertStringContainsString('One puzzle added to your library', $html);

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $collectionId = $database->fetchOne('SELECT id FROM collection WHERE player_id = :p AND name = :n', ['p' => PlayerFixture::PLAYER_WITH_STRIPE, 'n' => 'Scanned pile']);
        self::assertIsString($collectionId);
        self::assertSame('1', $database->fetchOne('SELECT count(*)::text FROM collection_item WHERE collection_id = :c AND puzzle_id = :z', ['c' => $collectionId, 'z' => PuzzleFixture::PUZZLE_6000]));

        $component = $tray->component();
        assert($component instanceof MultiscanTray);
        self::assertSame($collectionId, $component->collectionId, 'the picker now holds the created collection');
    }

    public function testAPuzzleTurnedSecretAfterTheScanIsTakenOutOnApply(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client, data: ['presetAction' => 'lend']);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_300]);
        $tray->set('person', '#' . self::playerCode(PlayerFixture::PLAYER_WITH_FAVORITES));

        // It becomes a secret puzzle hidden from this player while it lies in the tray (PUZZLE_6000 is in a round of
        // a competition this player maintains - they would be told when it opens instead)
        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "UPDATE puzzle SET approved = false, hide_until = " . TestClock::SQL_NOW . " + INTERVAL '30 days' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_300],
        );

        $tray->call('apply');
        $html = $tray->render()->toString();

        self::assertStringContainsString('One scanned puzzle is no longer available and was taken out', $html);
        self::assertStringNotContainsString('Something went wrong', $html);
        self::assertSame([PuzzleFixture::PUZZLE_6000], array_column(self::rows($tray), 'puzzleId'));

        // Applying again goes through with the rest
        $tray->call('apply');
        $html = $tray->render()->toString();
        self::assertStringContainsString('One puzzle lent to ' . PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $html);
    }

    public function testAPuzzleMergedAwayAfterTheScanBecomesThePuzzleItWasMergedInto(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $mergedId = $this->quickAddedPuzzle($tray);
        $this->mergeAway($mergedId, PuzzleFixture::PUZZLE_6000);

        $tray->call('dismissError');
        $html = $tray->render()->toString();

        self::assertSame([PuzzleFixture::PUZZLE_6000], array_column(self::rows($tray), 'puzzleId'));
        self::assertStringContainsString('Puzzle 18', $html);

        $tray->call('apply');
        $html = $tray->render()->toString();
        self::assertStringContainsString('One puzzle added to your library', $html);
    }

    public function testAPuzzleMergedIntoOneAlreadyInTheTrayLeavesOneRow(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $mergedId = $this->quickAddedPuzzle($tray);
        $this->mergeAway($mergedId, PuzzleFixture::PUZZLE_6000);

        $tray->call('dismissError');

        self::assertSame([PuzzleFixture::PUZZLE_6000], array_column(self::rows($tray), 'puzzleId'));
    }

    public function testAPuzzleDeletedAfterTheScanIsNoLongerApplied(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);

        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $deletedId = $this->quickAddedPuzzle($tray);
        self::getContainer()->get(Connection::class)->executeStatement('DELETE FROM puzzle WHERE id = :id', ['id' => $deletedId]);

        $tray->call('apply');
        $html = $tray->render()->toString();

        self::assertStringContainsString('One puzzle added to your library', $html);
        self::assertSame([['resolved', PuzzleFixture::PUZZLE_6000], ['unknown', null]], array_map(
            static fn (array $row): array => [$row['state'], $row['puzzleId']],
            self::rows($tray),
        ));
    }

    /**
     * A puzzle of its own (no times, no lists) so a test may delete it.
     */
    private function quickAddedPuzzle(TestLiveComponent $tray): string
    {
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_UNKNOWN]);
        $tray->call('toggleQuickAdd');
        $tray->set('newName', 'Scanned box');
        $tray->set('newPiecesCount', '1000');
        $tray->call('createPuzzle', files: ['photo' => self::boxPhoto()]);

        $rows = self::rows($tray);
        $puzzleId = $rows[count($rows) - 1]['puzzleId'];
        self::assertNotNull($puzzleId);

        return $puzzleId;
    }

    private function mergeAway(string $puzzleId, string $survivorId): void
    {
        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('DELETE FROM puzzle WHERE id = :id', ['id' => $puzzleId]);
        $database->executeStatement(
            'INSERT INTO puzzle_redirect (id, old_puzzle_id, survivor_puzzle_id, created_at) VALUES (:id, :old, :survivor, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'old' => $puzzleId, 'survivor' => $survivorId],
        );
    }

    /**
     * A scan is one round trip per box: the cost must not grow with the tray.
     * Measured: 6 queries (user, lookup, statuses, hydration, collections, session); budget leaves a little slack.
     */
    public function testScanAndApplyStayWithinAQueryBudgetWhateverTheTraySize(): void
    {
        $client = self::createClient();
        $tray = $this->tray($client);
        // The helper's first call also performs the mount request; the profiler counts one request only
        $tray->render();

        $this->startCountingQueries($client);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_6000]);
        $first = $this->queryCount($client);

        foreach ([PuzzleFixture::EAN_PUZZLE_300, PuzzleFixture::EAN_PUZZLE_2000, PuzzleFixture::EAN_PUZZLE_1500_02, PuzzleFixture::EAN_PUZZLE_1500_01] as $ean) {
            $tray->call('scan', ['ean' => $ean]);
        }

        $this->startCountingQueries($client);
        $tray->call('scan', ['ean' => PuzzleFixture::EAN_PUZZLE_500_03]);
        $sixth = $this->queryCount($client);

        self::assertLessThanOrEqual(8, $first, 'a scan into an empty tray costs too many queries: ' . $first);
        self::assertSame($first, $sixth, 'a scan must cost the same with 6 rows as with 1 (no per-row queries)');

        $tray->set('action', 'add_to_wishlist');
        $this->startCountingQueries($client);
        $tray->call('apply');
        $apply = $this->queryCount($client);

        // 2 eligible rows (6000, 500_03): one query per written row is the price of reusing the single handlers
        self::assertLessThanOrEqual(30, $apply, 'apply costs too many queries: ' . $apply);
    }

    private static function playerCode(string $playerId): string
    {
        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);

        $code = $database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $playerId]);
        assert(is_string($code));

        return $code;
    }

    private static function number(mixed $value): int
    {
        assert(is_numeric($value));

        return (int) $value;
    }
}
