<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Component;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Component\MultiscanTray;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * What a barcode adds to the multiscan tray when several puzzles come in one box
 * (docs/features/multi-box/README.md). PUZZLE_4000 and PUZZLE_5000 carry one code, PUZZLE_9000 has none,
 * PUZZLE_6000 has its own; PLAYER_ADMIN has none of them.
 *
 * @phpstan-import-type TrayRow from MultiscanTray
 */
final class MultiscanBoxTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private const string A = PuzzleFixture::PUZZLE_4000;
    private const string B = PuzzleFixture::PUZZLE_5000;
    private const string C = PuzzleFixture::PUZZLE_9000;
    private const string OWN = PuzzleFixture::PUZZLE_6000;
    private const string CODE = PuzzleFixture::EAN_SHARED_4000_5000;
    private const string OWN_CODE = PuzzleFixture::EAN_PUZZLE_6000;
    // EanParityMisread: what a phone sometimes reads instead of CODE
    private const string CODE_MISREAD = '0045570999996';
    private const string OTHER_CODE = '4005556174904';
    private const string UNKNOWN_CODE = '5012345678900';

    private KernelBrowser $client;
    private Connection $database;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testOneScanAddsTheWholeBoxAndWhatIsUntickedStaysOut(): void
    {
        // C has no barcode in the catalogue, the puzzle with its own code is "all of it as one picture"
        $this->box([self::A, self::B, self::C, new PuzzleBoxPlace(self::OWN, null, true)]);
        $tray = $this->tray();
        $tray->call('scan', ['ean' => self::CODE]);
        $html = $tray->render()->toString();

        self::assertSame([self::A => 'resolved', self::B => 'resolved', self::C => 'resolved'], self::states($tray), 'never the whole as one');
        self::assertStringContainsString('data-multiscan-notice="found"', $html);
        self::assertStringContainsString('data-multiscan-notice-name="Happy Days"', $html);
        self::assertStringContainsString('All 3 puzzles', $html);
        self::assertStringContainsString('Add 3', $html);
        self::assertSame(1, substr_count($html, 'id="multiscan-row-'), 'one entry');
        self::assertSame(3, substr_count($html, 'aria-checked="true"'));
        self::assertStringContainsString('data-multiscan-open-eans=""', $html);

        $tray->call('tick', ['row' => self::keyOf($tray, self::B)]);
        // The camera still looks at the box
        $tray->call('scan', ['ean' => self::CODE]);
        $html = $tray->render()->toString();
        self::assertSame([self::A => 'resolved', self::B => 'left_out', self::C => 'resolved'], self::states($tray));
        self::assertStringContainsString('data-multiscan-notice="duplicate"', $html);
        self::assertStringContainsString('data-multiscan-notice-row="' . self::rows($tray)[0]['key'] . '"', $html);
        self::assertStringContainsString('2 of 3 puzzles', $html);
        self::assertStringContainsString('Add 2', $html);

        $tray->call('apply');
        self::assertEqualsCanonicalizing([self::A, self::C], $this->inTheLibrary());
        self::assertSame(2, self::component($tray)->doneCount());

        $tray->call('tick', ['row' => self::keyOf($tray, self::B)]);
        self::assertSame(0, self::component($tray)->doneCount(), 'something in the box is left to do');
        self::assertStringContainsString('All 3 puzzles', $tray->render()->toString());

        $tray->call('remove', ['row' => self::rows($tray)[0]['key']]);
        self::assertSame([], self::rows($tray));
    }

    public function testABoxAndAPuzzleWithOneBarcodeAreEachAChoice(): void
    {
        $this->print(self::CODE, self::OWN);
        $boxId = $this->box([self::A, self::B]);
        $tray = $this->tray();
        $tray->call('scan', ['ean' => self::CODE]);
        $html = $tray->render()->toString();
        self::assertSame(['ambiguous'], array_column(self::rows($tray), 'state'));
        self::assertStringContainsString('Which one do you have?', $html);
        self::assertStringContainsString('2 puzzles in this box', $html);
        self::assertStringNotContainsString('They are all in my box', $html);
        self::assertSame([self::OWN], self::rows($tray)[0]['candidateIds'], 'a puzzle of the box is no choice of its own');

        $row = self::rows($tray)[0]['key'];
        $tray->call('chooseBox', ['row' => $row, 'boxId' => Uuid::uuid7()->toString()]);
        self::assertSame(['ambiguous'], array_column(self::rows($tray), 'state'), 'only a box the code offers');
        $tray->call('chooseBox', ['row' => $row, 'boxId' => $boxId]);
        self::assertSame([self::A => 'resolved', self::B => 'resolved'], self::states($tray));
        self::assertStringContainsString('data-multiscan-open-eans="' . self::CODE . '"', $tray->render()->toString());

        // Scanned again: the one thing left goes straight in, then it is a duplicate
        $tray->call('scan', ['ean' => self::CODE]);
        self::assertSame([self::A => 'resolved', self::B => 'resolved', self::OWN => 'resolved'], self::states($tray));
        $tray->call('scan', ['ean' => self::CODE]);
        self::assertCount(3, self::rows($tray));

        // "Not this one?" on the box asks again, in the place of the whole box
        $tray->call('remove', ['row' => self::keyOf($tray, self::OWN)]);
        $tray->call('reopen', ['row' => self::rows($tray)[0]['key']]);
        self::assertSame(['ambiguous'], array_column(self::rows($tray), 'state'));
        self::assertSame([$boxId], self::rows($tray)[0]['boxIds']);
    }

    public function testNobodyAnsweredYetAllInMyBoxAddsAllAndTellsTheModerators(): void
    {
        $tray = $this->tray();
        $tray->call('scan', ['ean' => self::CODE]);
        self::assertStringContainsString('They are all in my box', $tray->render()->toString());
        $tray->call('allInMyBox', ['row' => self::rows($tray)[0]['key']]);
        self::assertStringContainsString('data-multiscan-notice="suggested"', $tray->render()->toString());
        self::assertEqualsCanonicalizing([self::A => 'resolved', self::B => 'resolved'], self::states($tray));
        $asked = $this->database->fetchOne('SELECT puzzle_ids FROM puzzle_box_suggestion');
        self::assertIsString($asked);
        self::assertStringContainsString(self::A, $asked);
        self::assertStringContainsString(self::B, $asked);
        self::assertSame(0, $this->database->fetchOne('SELECT count(*) FROM puzzle_box'), 'a player never makes it a box');
    }

    public function testSeparateBoxesAskWhichOneAndNeverOfferAll(): void
    {
        $id = Uuid::uuid7()->toString();
        $this->database->executeStatement('INSERT INTO puzzle_box_separation (id, decided_at, decided_by_id) VALUES (:id, ' . TestClock::SQL_NOW . ', :id)', ['id' => $id]);

        foreach ([self::A, self::B] as $puzzleId) {
            $this->database->executeStatement('INSERT INTO puzzle_box_separation_item (id, separation_id, puzzle_id) VALUES (:id, :separation, :puzzle)', ['id' => Uuid::uuid7()->toString(), 'separation' => $id, 'puzzle' => $puzzleId]);
        }

        $tray = $this->tray();
        $tray->call('scan', ['ean' => self::CODE]);
        $html = $tray->render()->toString();
        self::assertStringContainsString('Which one do you have?', $html);
        self::assertStringNotContainsString('They are all in my box', $html);
        $tray->call('allInMyBox', ['row' => self::rows($tray)[0]['key']]);
        self::assertSame(['ambiguous'], array_column(self::rows($tray), 'state'));
    }

    public function testAPuzzleScannedByItsOwnBarcodeBelongsToTheBoxInTheTray(): void
    {
        $this->box([self::A, self::B, self::OWN]);
        $tray = $this->tray();
        $tray->call('scan', ['ean' => self::OWN_CODE]);
        self::assertSame([self::OWN => 'resolved'], self::states($tray), 'its own barcode is that puzzle alone');

        $tray->call('scan', ['ean' => self::CODE]);
        self::assertCount(3, self::rows($tray));
        self::assertCount(1, self::component($tray)->entries());

        // Unticked, then in hand after all
        $tray->call('tick', ['row' => self::keyOf($tray, self::OWN)]);
        $tray->call('scan', ['ean' => self::OWN_CODE]);
        self::assertSame('resolved', self::states($tray)[self::OWN]);
        self::assertCount(3, self::rows($tray));
    }

    public function testNotThisBoxFindsTheRightPuzzleInItsPlace(): void
    {
        $this->box([self::A, self::B]);
        $tray = $this->tray();
        $tray->call('scan', ['ean' => self::CODE]);
        $tray->call('reopen', ['row' => self::rows($tray)[0]['key']]);
        self::assertStringContainsString('Happy Days', $tray->render()->toString());
        self::assertSame('Happy Days', self::component($tray)->rejectedBoxName());
        self::assertEqualsCanonicalizing([self::A, self::B], self::component($tray)->rejectedIds);
        self::assertCount(2, self::rows($tray), 'the box stays until another puzzle is found');

        $tray->call('link', ['puzzleId' => self::OWN]);
        self::assertSame([self::OWN => 'resolved'], self::states($tray));
        self::assertNull(self::rows($tray)[0]['boxId']);
    }

    public function testATrayComesBackWithItsBoxAndABoxTakenApartLeavesItsPuzzles(): void
    {
        $boxId = $this->box([self::A, self::B, self::C]);
        $tray = $this->tray();
        $tray->call('restore', ['state' => (string) json_encode(['rows' => [
            ['ean' => self::CODE, 'puzzleId' => self::A, 'done' => true, 'box' => $boxId, 'leftOut' => false],
            ['ean' => self::CODE, 'puzzleId' => self::B, 'done' => false, 'box' => $boxId, 'leftOut' => true],
            ['ean' => self::CODE, 'puzzleId' => self::C, 'done' => false, 'box' => $boxId, 'leftOut' => false],
            // Not of the box, whatever the browser says
            ['ean' => self::OWN_CODE, 'puzzleId' => self::OWN, 'done' => false, 'box' => $boxId, 'leftOut' => false],
        ]])]);
        self::assertSame([self::A => 'resolved', self::B => 'left_out', self::C => 'resolved', self::OWN => 'resolved'], self::states($tray));
        self::assertSame([$boxId, $boxId, $boxId, null], array_column(self::rows($tray), 'boxId'));
        self::assertSame([self::rows($tray)[0]['key']], self::component($tray)->doneKeys);

        $this->database->executeStatement('DELETE FROM puzzle_box_item');
        $this->database->executeStatement('DELETE FROM puzzle_box');
        $tray->call('dismissError');
        self::assertSame([self::A => 'resolved', self::C => 'resolved', self::OWN => 'resolved'], self::states($tray));
        self::assertSame([null, null, null], array_column(self::rows($tray), 'boxId'));
    }

    public function testAFullTrayTakesABoxWholeOrNotAtAll(): void
    {
        $this->box([self::A, self::B, self::C]);
        $tray = $this->tray(['rows' => self::unknownRows(MultiscanTray::MAX_ROWS - 2)]);
        $tray->call('scan', ['ean' => self::CODE]);
        self::assertStringContainsString('data-multiscan-notice="full"', $tray->render()->toString());
        self::assertCount(MultiscanTray::MAX_ROWS - 2, self::rows($tray));

        // One more place and it fits
        $tray->call('remove', ['row' => 'r0']);
        $tray->call('scan', ['ean' => self::CODE]);
        self::assertCount(MultiscanTray::MAX_ROWS, self::rows($tray));

        // Applied, the box gives way as one
        $tray->set('action', 'add_to_wishlist');
        $tray->call('apply');
        self::assertSame(3, self::component($tray)->doneCount());
        $tray->call('scan', ['ean' => self::OWN_CODE]);
        self::assertCount(MultiscanTray::MAX_ROWS - 2, self::rows($tray));
        self::assertSame([self::OWN => 'resolved'], self::states($tray));
    }

    public function testAPuzzleOfTwoBoxesIsNeverLostAndNoBoxStaysHalf(): void
    {
        $first = $this->box([self::A, self::B]);
        $second = $this->box([self::A, self::C], self::OTHER_CODE);
        $tray = $this->tray();
        $scanBoth = static function () use ($tray): void {
            $tray->call('scan', ['ean' => self::CODE]);
            $tray->call('scan', ['ean' => self::OTHER_CODE]);
        };

        // Ticked in the first box: shown there, and the second one gets it when the first goes
        $scanBoth();
        self::assertSame([self::A => $first, self::B => $first, self::C => $second], self::boxesOf($tray));
        $tray->call('remove', ['row' => self::keyOf($tray, self::B)]);
        self::assertSame([self::C => $second, self::A => $second], self::boxesOf($tray));
        self::assertStringContainsString('All 2 puzzles', $tray->render()->toString());

        // Unticked in the first box: it is in the second one
        $tray->call('remove', ['row' => self::keyOf($tray, self::C)]);
        $tray->call('scan', ['ean' => self::CODE]);
        $tray->call('tick', ['row' => self::keyOf($tray, self::A)]);
        $tray->call('scan', ['ean' => self::OTHER_CODE]);
        self::assertSame([self::B => $first, self::A => $second, self::C => $second], self::boxesOf($tray));
        self::assertSame(['resolved', 'resolved', 'resolved'], array_values(self::states($tray)));
    }

    public function testWhatWasTakenOutStaysOutAndABoxNeverJoinsByItself(): void
    {
        $tray = $this->tray();
        $tray->call('scan', ['ean' => self::CODE]);
        $tray->call('allInMyBox', ['row' => self::rows($tray)[0]['key']]);
        $tray->call('remove', ['row' => self::keyOf($tray, self::B)]);
        self::assertStringContainsString('data-multiscan-open-eans=""', $tray->render()->toString());
        $tray->call('scan', ['ean' => self::CODE]);
        self::assertSame([self::A => 'resolved'], self::states($tray));

        // Also after a reload
        $saved = ['rows' => [['ean' => self::CODE, 'puzzleId' => self::A, 'done' => false, 'offers' => self::rows($tray)[0]['candidateIds']]]];
        $tray = $this->tray();
        $tray->call('restore', ['state' => (string) json_encode($saved)]);
        $tray->call('scan', ['ean' => self::CODE]);
        self::assertSame([self::A => 'resolved'], self::states($tray));
        // ... and "Not this one?" is the way back to it
        $tray->call('reopen', ['row' => self::rows($tray)[0]['key']]);
        self::assertCount(2, self::rows($tray)[0]['candidateIds']);

        $this->print(self::CODE, self::OWN);
        $boxId = $this->box([self::A, self::B]);
        $tray = $this->tray();
        $tray->call('scan', ['ean' => self::CODE]);
        $tray->call('choose', ['row' => self::rows($tray)[0]['key'], 'puzzleId' => self::OWN]);
        $tray->call('scan', ['ean' => self::CODE]);
        self::assertSame(['resolved', 'ambiguous'], array_column(self::rows($tray), 'state'), 'the whole box asks first');
        $tray->call('remove', ['row' => self::rows($tray)[1]['key']]);
        $tray->call('scan', ['ean' => self::CODE]);
        self::assertSame([self::OWN => 'resolved'], self::states($tray), 'no is no: ' . $boxId);
    }

    public function testAnUntickedPuzzleFoundInAnotherWayIsTickedInItsBox(): void
    {
        $this->box([self::A, self::B, self::OWN]);
        $tray = $this->tray();
        $tray->call('scan', ['ean' => self::CODE]);
        $tray->call('tick', ['row' => self::keyOf($tray, self::OWN)]);
        $tray->call('scan', ['ean' => self::UNKNOWN_CODE]);
        $tray->call('link', ['puzzleId' => self::OWN]);
        self::assertSame([self::A => 'resolved', self::B => 'resolved', self::OWN => 'resolved'], self::states($tray));
        self::assertCount(3, self::rows($tray), 'the unknown code is that puzzle');
        self::assertStringContainsString('data-multiscan-notice="linked"', $tray->render()->toString());

        // The same with a tray that is full
        $rows = self::rows($tray);
        $rows = array_map(static fn (array $row): array => $row['puzzleId'] === self::OWN ? array_replace($row, ['state' => 'left_out']) : $row, $rows);
        $tray = $this->tray(['rows' => [...$rows, ...self::unknownRows(MultiscanTray::MAX_ROWS - 3)]]);
        $tray->call('scan', ['ean' => self::OWN_CODE]);
        self::assertSame('resolved', self::states($tray)[self::OWN]);
        $tray->call('scan', ['ean' => self::UNKNOWN_CODE]);
        self::assertCount(MultiscanTray::MAX_ROWS, self::rows($tray));
    }

    public function testAMisreadCodeStillMeansTheWholeBox(): void
    {
        // Only one puzzle of the box carries the code in the catalogue
        $this->box([self::A, self::C]);
        $this->database->executeStatement("UPDATE puzzle SET ean = NULL, search_codes = '' WHERE id = :id", ['id' => self::B]);
        $tray = $this->tray();
        $tray->call('scan', ['ean' => self::CODE_MISREAD]);
        self::assertSame([self::A => 'resolved', self::C => 'resolved'], self::states($tray));
    }

    public function testAChooserOffersTheWholeBoxAlsoWithAPuzzleWaitingForApproval(): void
    {
        $this->print(self::CODE, self::OWN);
        $boxId = $this->box([self::A, self::B]);
        $this->database->executeStatement('UPDATE puzzle SET approved = false WHERE id = :id', ['id' => self::B]);
        $tray = $this->tray();
        $tray->call('scan', ['ean' => self::CODE]);
        self::assertStringContainsString('2 puzzles in this box', $tray->render()->toString());
        $tray->call('chooseBox', ['row' => self::rows($tray)[0]['key'], 'boxId' => $boxId]);
        self::assertSame([self::A => 'resolved', self::B => 'resolved'], self::states($tray));
    }

    public function testATrayRestoredAfterItsBoxWasTakenApartKeepsWhatWasUntickedOut(): void
    {
        $tray = $this->tray();
        $gone = Uuid::uuid7()->toString();
        $tray->call('restore', ['state' => (string) json_encode(['rows' => [
            ['ean' => self::CODE, 'puzzleId' => self::A, 'done' => false, 'box' => $gone, 'leftOut' => false],
            ['ean' => self::CODE, 'puzzleId' => self::B, 'done' => false, 'box' => $gone, 'leftOut' => true],
        ]])]);
        self::assertSame([self::A => 'resolved'], self::states($tray));
    }

    public function testAHalfFilledNewPuzzleComesBackWhenOnlyTheBoxCarriesTheCode(): void
    {
        $boxId = $this->box([self::C, self::OWN], self::OTHER_CODE);
        $tray = $this->tray();
        $tray->call('restore', ['state' => (string) json_encode([
            'rows' => [
                ['ean' => self::OTHER_CODE, 'puzzleId' => self::C, 'done' => false, 'box' => $boxId, 'leftOut' => false],
                ['ean' => self::OTHER_CODE, 'puzzleId' => self::OWN, 'done' => false, 'box' => $boxId, 'leftOut' => false],
            ],
            'sheet' => ['ean' => self::OTHER_CODE, 'rejected' => [self::C, self::OWN], 'rowPuzzleId' => self::C, 'quickAddOpen' => true, 'name' => 'Third one'],
        ])]);
        self::assertSame('Third one', self::component($tray)->newName);
        self::assertSame([self::C, self::OWN], self::component($tray)->rejectedIds);
    }

    /**
     * @return list<TrayRow>
     */
    private static function unknownRows(int $count): array
    {
        return array_map(static fn (int $i): array => ['key' => 'r' . $i, 'ean' => '400555677' . $i, 'puzzleId' => null, 'state' => 'unknown', 'candidateIds' => [], 'boxId' => null, 'boxIds' => [], 'undecided' => false, 'foundIds' => []], range(0, $count - 1));
    }

    /**
     * @phpstan-impure
     * @return array<string, null|string>
     */
    private static function boxesOf(TestLiveComponent $tray): array
    {
        return array_column(self::rows($tray), 'boxId', 'puzzleId');
    }

    /**
     * @param list<string|PuzzleBoxPlace> $puzzles
     */
    private function box(array $puzzles, string $code = self::CODE): string
    {
        return PuzzleBoxSeeding::box(self::getContainer()->get(MessageBusInterface::class), $puzzles, eans: [$code]);
    }

    private function print(string $ean, string $puzzleId): void
    {
        $this->database->executeStatement('UPDATE puzzle SET ean = :ean, search_codes = :codes WHERE id = :id', ['ean' => $ean, 'codes' => "\ne:" . $ean . "\n", 'id' => $puzzleId]);
    }

    /**
     * @return list<string>
     */
    private function inTheLibrary(): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn('SELECT puzzle_id FROM collection_item WHERE player_id = :player AND puzzle_id IN (:a, :b, :c)', ['player' => PlayerFixture::PLAYER_ADMIN, 'a' => self::A, 'b' => self::B, 'c' => self::C]);

        return $ids;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function tray(array $data = []): TestLiveComponent
    {
        TestingLogin::asPlayer($this->client, PlayerFixture::PLAYER_ADMIN);
        $component = $this->createLiveComponent('MultiscanTray', $data, $this->client);
        $component->setRouteLocale('en');

        return $component;
    }

    private static function component(TestLiveComponent $tray): MultiscanTray
    {
        $component = $tray->component();
        assert($component instanceof MultiscanTray);

        return $component;
    }

    /**
     * @phpstan-impure
     * @return list<TrayRow>
     */
    private static function rows(TestLiveComponent $tray): array
    {
        return self::component($tray)->rows;
    }

    /**
     * @phpstan-impure
     * @return array<string, string>
     */
    private static function states(TestLiveComponent $tray): array
    {
        $states = [];

        foreach (self::rows($tray) as $row) {
            if ($row['puzzleId'] !== null) {
                $states[$row['puzzleId']] = $row['state'];
            }
        }

        return $states;
    }

    private static function keyOf(TestLiveComponent $tray, string $puzzleId): string
    {
        foreach (self::rows($tray) as $row) {
            if ($row['puzzleId'] === $puzzleId) {
                return $row['key'];
            }
        }

        self::fail('Not in the tray: ' . $puzzleId);
    }
}
