<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\FindPuzzlesByScannedEan;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Query\GetScannedBarcodeMeaning;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Results\PuzzleInBox;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Results\ScannedBarcodeMeaning;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class GetScannedBarcodeMeaningTest extends KernelTestCase
{
    private const string EAN = '4005556174904';
    private const string A = PuzzleFixture::PUZZLE_500_01;
    private const string B = PuzzleFixture::PUZZLE_500_02;
    private const string C = PuzzleFixture::PUZZLE_500_03;
    private const string D = PuzzleFixture::PUZZLE_500_04;

    private Connection $database;
    private MessageBusInterface $messageBus;

    protected function setUp(): void
    {
        $this->database = self::getContainer()->get(Connection::class);
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL, hide_image_until = NULL, approved = true');
        $this->database->executeStatement('UPDATE puzzle SET ean = NULL, search_codes = NULL WHERE id IN (:a, :b, :c, :d)', ['a' => self::A, 'b' => self::B, 'c' => self::C, 'd' => self::D]);
    }

    public function testPuzzlesNobodyAnsweredAboutAreUndecided(): void
    {
        $this->print(self::A, self::B);
        $meaning = $this->scan();
        self::assertTrue($meaning->isUndecided());
        self::assertSame([[], [self::A, self::B]], self::told($meaning));

        $this->separate(self::A, self::B);
        $meaning = $this->scan();
        self::assertFalse($meaning->isUndecided());
        self::assertTrue($meaning->toldApart);
        self::assertSame([[], [self::A, self::B]], self::told($meaning));

        // One more puzzle nobody has seen next to them asks again
        $this->print(self::C);
        self::assertTrue($this->scan()->isUndecided());
    }

    public function testAConfirmedBoxIsTheWholeBox(): void
    {
        $this->print(self::A, self::B);
        // C has no barcode in the catalogue, D is all of it as one picture
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B, self::C, new PuzzleBoxPlace(self::D, null, true)], eans: [self::EAN]);
        $meaning = $this->scan();
        self::assertSame($boxId, $meaning->theBox()?->boxId);
        self::assertSame([[[self::A, self::B, self::C]], []], self::told($meaning));
        self::assertSame([self::D], array_map(static fn (PuzzleInBox $puzzle): string => $puzzle->puzzleId, $meaning->theBox()->wholes));
        self::assertSame($boxId, $this->scan('0' . self::EAN)->theBox()?->boxId, 'printed with a leading zero');

        // A secret member is not there, not even as a number; an unapproved one only when the barcode finds it anyway
        $this->database->executeStatement("UPDATE puzzle SET hide_until = '2199-01-01' WHERE id = :id", ['id' => self::B]);
        $this->database->executeStatement('UPDATE puzzle SET approved = false WHERE id IN (:a, :c)', ['a' => self::A, 'c' => self::C]);
        self::assertSame([[[self::A]], []], self::told($this->scan()));
    }

    public function testABoxNobodyMayKnowAboutLeavesThePuzzle(): void
    {
        $this->print(self::A, self::B);
        PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B], eans: [self::EAN]);
        $this->database->executeStatement("UPDATE puzzle SET hide_image_until = '2199-01-01' WHERE id = :id", ['id' => self::B]);
        $meaning = $this->scan();
        self::assertSame([[], [self::A]], self::told($meaning));
        self::assertSame(self::A, $meaning->thePuzzle()?->puzzleId);
        self::assertFalse($meaning->isUndecided());
    }

    public function testBoxesAndPuzzlesWithOneBarcodeAreEachAChoice(): void
    {
        $this->print(self::A, self::B, self::C);
        PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B], eans: [self::EAN]);
        $meaning = $this->scan();
        self::assertNull($meaning->theBox());
        self::assertNull($meaning->thePuzzle());
        self::assertFalse($meaning->isUndecided());
        self::assertSame([[[self::A, self::B]], [self::C]], self::told($meaning));

        PuzzleBoxSeeding::box($this->messageBus, [self::C, self::D], eans: [self::EAN]);
        self::assertSame([[[self::A, self::B], [self::C, self::D]], []], self::told($this->scan()));
        self::assertNull($this->scan()->theBox());
    }

    public function testAPuzzlesOwnBarcodeIsThatPuzzle(): void
    {
        $this->print(self::A);
        PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B], eans: ['4005556151264']);
        self::assertSame(self::A, $this->scan()->thePuzzle()?->puzzleId);

        // The code of the box finds it although no puzzle carries it
        self::assertSame([[[self::A, self::B]], []], self::told($this->scan('4005556151264')));
        self::assertSame([[], []], self::told($this->scan('4005556000005')));
    }

    public function testTheBoxOfAPageIsFoundByItsId(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $boxes = self::getContainer()->get(GetPuzzleBoxes::class);
        self::assertSame(2, $boxes->byId($boxId)?->count());
        self::assertNull($boxes->byId('nonsense'));
        self::assertNull($boxes->byId(self::A));
        $this->database->executeStatement('UPDATE puzzle SET approved = false WHERE id = :id', ['id' => self::B]);
        self::assertNull($boxes->byId($boxId), 'one puzzle is no box to show');
    }

    public function testABoxIsFoundByItsName(): void
    {
        $search = self::getContainer()->get(SearchPuzzle::class);
        $found = static fn (string $typed): array => array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId, $search->byUserInput(null, $typed, PiecesRange::any(), null));
        self::assertSame([], $found('zimni pohoda'));

        PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B], 'Zimní pohoda: 2 v 1');
        self::assertEqualsCanonicalizing([self::A, self::B], $found('zimni pohoda'));
        self::assertSame(2, $search->countByUserInput(null, 'zimni pohoda', PiecesRange::any(), null));

        // Not approved yet, or secret: the box has one puzzle to show, so it is no box to anybody
        $this->database->executeStatement('UPDATE puzzle SET approved = false WHERE id = :id', ['id' => self::B]);
        self::assertSame([], $found('zimni pohoda'));
        $this->database->executeStatement("UPDATE puzzle SET approved = true, hide_image_until = '2199-01-01' WHERE id = :id", ['id' => self::B]);
        self::assertSame([], $found('zimni pohoda'));
    }

    private function scan(string $ean = self::EAN): ScannedBarcodeMeaning
    {
        return self::getContainer()->get(GetScannedBarcodeMeaning::class)->of($ean, self::getContainer()->get(FindPuzzlesByScannedEan::class)->byEan($ean)->puzzles);
    }

    private function print(string ...$puzzleIds): void
    {
        foreach ($puzzleIds as $puzzleId) {
            $this->database->executeStatement('UPDATE puzzle SET ean = :ean, search_codes = :codes WHERE id = :id', ['ean' => self::EAN, 'codes' => "\ne:" . self::EAN . "\n", 'id' => $puzzleId]);
        }
    }

    private function separate(string ...$puzzleIds): void
    {
        $id = Uuid::uuid7()->toString();
        $this->database->executeStatement('INSERT INTO puzzle_box_separation (id, decided_at, decided_by_id) VALUES (:id, ' . TestClock::SQL_NOW . ', :id)', ['id' => $id]);

        foreach ($puzzleIds as $puzzleId) {
            $this->database->executeStatement('INSERT INTO puzzle_box_separation_item (id, separation_id, puzzle_id) VALUES (:id, :separation, :puzzle)', ['id' => Uuid::uuid7()->toString(), 'separation' => $id, 'puzzle' => $puzzleId]);
        }
    }

    /**
     * @return array{list<list<string>>, list<string>}
     */
    private static function told(ScannedBarcodeMeaning $meaning): array
    {
        $singles = array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId, $meaning->singles);
        sort($singles);

        return [
            array_map(static fn ($box): array => array_map(static fn (PuzzleInBox $puzzle): string => $puzzle->puzzleId, $box->puzzles), $meaning->boxes),
            $singles,
        ];
    }
}
