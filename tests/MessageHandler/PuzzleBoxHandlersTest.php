<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleModerationDecision;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\ConfirmSeparatePuzzleBoxes;
use SpeedPuzzling\Web\Message\CreatePuzzleBox;
use SpeedPuzzling\Web\Message\DeletePuzzleBox;
use SpeedPuzzling\Web\Message\EditPuzzleBox;
use SpeedPuzzling\Web\Message\RebuildPuzzleBoxSearchKeys;
use SpeedPuzzling\Web\Message\SplitPuzzleBox;
use SpeedPuzzling\Web\Query\IsPuzzleInUse;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNames;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Confirming, changing, splitting and undoing a box, and "separate boxes" (docs/features/multi-box/README.md)
 */
final class PuzzleBoxHandlersTest extends KernelTestCase
{
    private const string A = PuzzleFixture::PUZZLE_500_01;
    private const string B = PuzzleFixture::PUZZLE_500_02;
    private const string C = PuzzleFixture::PUZZLE_500_03;
    private const string D = PuzzleFixture::PUZZLE_500_04;

    private MessageBusInterface $messageBus;
    private PuzzleBoxRepository $boxes;
    private EntityManagerInterface $entityManager;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->boxes = $container->get(PuzzleBoxRepository::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->database = $container->get(Connection::class);
    }

    public function testABoxKeepsItsPuzzlesInOrderAndTheBarcodeTheyShare(): void
    {
        $this->ean(self::A, '4005556174904, 4005556111111');
        $this->ean(self::B, '4005556174904');
        $this->ean(self::C, '4005556222222');

        $boxId = PuzzleBoxSeeding::box($this->messageBus, [
            new PuzzleBoxPlace(self::C, ' Day 1 '),
            new PuzzleBoxPlace(self::A, ''),
            self::B,
            new PuzzleBoxPlace(self::D, 'Everything', wholeAsOne: true),
        ], '  Happy Days No6 ');
        $this->entityManager->clear();

        $box = $this->boxes->get($boxId);
        self::assertSame('Happy Days No6', $box->name);
        self::assertSame('4005556174904', $box->ean, 'a code only one puzzle has is its own');
        self::assertSame(3, $box->puzzlesCount, 'the picture of all of them together is not one of those inside');
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $box->confirmedById->toString());
        self::assertSame([[self::C, 'Day 1', false], [self::A, null, false], [self::B, null, false], [self::D, 'Everything', true]], $this->placesOf($boxId));

        $decision = $this->decision(PuzzleModerationAction::BoxConfirmed);
        self::assertEqualsCanonicalizing([self::A, self::B, self::C, self::D], $decision->details['puzzleIds'] ?? null);
        self::assertSame($boxId, $decision->details['boxId'] ?? null);

        self::assertTrue(self::getContainer()->get(IsPuzzleInUse::class)->check(self::C));
    }

    public function testTheSameAnswerTwiceMakesOneBox(): void
    {
        $message = new CreatePuzzleBox(Uuid::uuid7(), PlayerFixture::PLAYER_ADMIN, 'Box', [new PuzzleBoxPlace(self::A), new PuzzleBoxPlace(self::B)]);
        $this->messageBus->dispatch($message);
        $this->messageBus->dispatch($message);
        self::assertSame(1, $this->rows('puzzle_box'));

        // Another moderator answered the same group: refused. A wider box, or one sharing a puzzle, is a new fact
        PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B, self::C]);
        PuzzleBoxSeeding::box($this->messageBus, [self::B, self::D]);
        self::assertSame(3, $this->rows('puzzle_box'));

        $this->expectException(InvalidPuzzleBox::class);
        PuzzleBoxSeeding::box($this->messageBus, [self::C, self::B]);
    }

    /**
     * @param list<PuzzleBoxPlace> $places
     * @param null|list<null|string> $eans
     * @param class-string<InvalidPuzzleBox|PuzzleNotFound> $exception
     */
    #[DataProvider('provideWrongBoxes')]
    public function testAWrongBoxIsRefusedAndNothingIsSaved(string $name, array $places, null|int $puzzlesCount, null|array $eans, string $exception = InvalidPuzzleBox::class): void
    {
        try {
            $this->messageBus->dispatch(new CreatePuzzleBox(Uuid::uuid7(), PlayerFixture::PLAYER_ADMIN, $name, $places, $puzzlesCount, $eans));
            self::fail('refused');
        } catch (InvalidPuzzleBox | PuzzleNotFound $refused) {
            self::assertInstanceOf($exception, $refused);
        }

        self::assertSame(0, $this->rows('puzzle_box'));
        self::assertSame(0, $this->rows('puzzle_box_item'));
    }

    /**
     * @return iterable<string, array{0: string, 1: list<PuzzleBoxPlace>, 2: null|int, 3: null|list<null|string>, 4?: class-string<InvalidPuzzleBox|PuzzleNotFound>}>
     */
    public static function provideWrongBoxes(): iterable
    {
        $two = [new PuzzleBoxPlace(self::A), new PuzzleBoxPlace(self::B)];

        yield 'no name' => ['  ', $two, null, null];
        yield 'one puzzle' => ['Box', [new PuzzleBoxPlace(self::A)], null, null];
        yield 'one puzzle twice' => ['Box', [new PuzzleBoxPlace(self::A), new PuzzleBoxPlace(strtoupper(self::A))], null, null];
        yield 'an unknown puzzle' => ['Box', [new PuzzleBoxPlace(self::A), new PuzzleBoxPlace('018d0099-0000-0000-0000-000000000000')], null, null, PuzzleNotFound::class];
        yield 'more listed than inside' => ['Box', [...$two, new PuzzleBoxPlace(self::C)], 2, null];
        yield 'a crate' => ['Box', $two, 101, null];
        yield 'no barcode' => ['Box', $two, null, ['see the lid']];
        yield 'a long label' => ['Box', [new PuzzleBoxPlace(self::A, str_repeat('x', 61)), new PuzzleBoxPlace(self::B)], null, null];
    }

    public function testAPuzzleKeptSecretWaitsForItsReveal(): void
    {
        $this->database->executeStatement('UPDATE puzzle SET approved = false, hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE id = :id", ['id' => self::B]);

        $this->expectException(PuzzleIsStillSecret::class);
        PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
    }

    public function testSeparateBoxesAreNotAnsweredAboutASecretPuzzleEither(): void
    {
        $this->database->executeStatement('UPDATE puzzle SET approved = false, hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE id = :id", ['id' => self::B]);

        $this->expectException(PuzzleIsStillSecret::class);
        $this->messageBus->dispatch(new ConfirmSeparatePuzzleBoxes(Uuid::uuid7(), PlayerFixture::PLAYER_ADMIN, [self::A, self::B]));
    }

    public function testEditingKeepsThePlacesThatStay(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B, self::C]);
        $idOf = fn (string $puzzleId): mixed => $this->database->fetchOne('SELECT id FROM puzzle_box_item WHERE puzzle_box_id = :box AND puzzle_id = :puzzle', ['box' => $boxId, 'puzzle' => $puzzleId]);
        $placeOfB = $idOf(self::B);
        $edit = new EditPuzzleBox($boxId, PlayerFixture::PLAYER_ADMIN, 'New name', [
            new PuzzleBoxPlace(self::D, 'Day 1'),
            new PuzzleBoxPlace(self::B, 'Day 2'),
        ], 4, ['4005556174904']);

        $this->messageBus->dispatch($edit);
        $this->entityManager->clear();

        self::assertSame([[self::D, 'Day 1', false], [self::B, 'Day 2', false]], $this->placesOf($boxId));
        self::assertSame($placeOfB, $idOf(self::B));
        $box = $this->boxes->get($boxId);
        self::assertSame(['New name', '4005556174904', 4], [$box->name, $box->ean, $box->puzzlesCount]);

        $decision = $this->decision(PuzzleModerationAction::BoxEdited);
        self::assertEqualsCanonicalizing([self::A, self::B, self::C, self::D], $decision->details['puzzleIds'] ?? null, 'also the ones taken out');

        // Saved again without a change: nothing to log
        $this->messageBus->dispatch($edit);
        self::assertSame(1, $this->rows('puzzle_moderation_decision', "action = 'box_edited'"));
    }

    public function testABoxHasNamesInOtherLanguagesAndTheLogKeepsThem(): void
    {
        $german = ['name' => 'Fröhliche-Tage', 'language' => 'de'];
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B, self::C, self::D], alternativeNames: new PuzzleNames([
            new PuzzleName(' Fröhliche-Tage ', 'DE'),
            new PuzzleName('happy days', 'fr'),
        ]));
        self::assertSame([$german], $this->boxes->get($boxId)->alternativeNames, 'the main name again is no other name');
        self::assertSame("\nhappy days\nfrohliche-tage\nfrohliche tage\nfrohlichetage\n", $this->boxes->get($boxId)->nameKey);

        $places = [new PuzzleBoxPlace(self::A), new PuzzleBoxPlace(self::B), new PuzzleBoxPlace(self::C), new PuzzleBoxPlace(self::D)];
        $edit = fn (null|PuzzleNames $names, null|string $language = null) => $this->messageBus->dispatch(new EditPuzzleBox($boxId, PlayerFixture::PLAYER_ADMIN, 'Happy Days', $places, 4, [], alternativeNames: $names, nameLanguage: $language));

        // Whoever does not ask for the names (a new puzzle joins its box) leaves them alone
        $edit(null);
        self::assertSame([$german], $this->boxes->get($boxId)->alternativeNames);

        $edit(new PuzzleNames([new PuzzleName('Jours heureux', 'fr')]), 'nl');
        $box = $this->boxes->get($boxId);
        self::assertSame([[['name' => 'Jours heureux', 'language' => 'fr']], 'nl'], [$box->alternativeNames, $box->nameLanguage]);
        $details = $this->decision(PuzzleModerationAction::BoxEdited)->details;
        self::assertEquals([['name' => 'Jours heureux', 'language' => 'fr']], $details['alternativeNames'] ?? null);
        self::assertSame('nl', $details['nameLanguage'] ?? null);
        $before = $details['before'] ?? null;
        self::assertIsArray($before);
        self::assertEquals([$german], $before['alternativeNames'] ?? null);

        // They are the names of the whole box: the part that leaves it has only its own
        $newBoxId = Uuid::uuid7();
        $this->messageBus->dispatch(new SplitPuzzleBox($boxId, $newBoxId, PlayerFixture::PLAYER_ADMIN, 'Other days', [self::A, self::B]));
        self::assertNotNull($this->boxes->get($boxId)->alternativeNames);
        self::assertNull($this->boxes->get($newBoxId->toString())->alternativeNames);

        // A key from before the other names is completed without a word, a wrong one is told
        $store = function (string $key) use ($boxId): void {
            $this->database->executeStatement('UPDATE puzzle_box SET name_key = :key WHERE id = :id', ['key' => $key, 'id' => $boxId]);
            $this->entityManager->clear();
        };
        $rebuilt = fn (): mixed => $this->messageBus->dispatch(new RebuildPuzzleBoxSearchKeys())->last(HandledStamp::class)?->getResult();
        $store('happy days');
        self::assertSame([], $rebuilt());
        self::assertSame("\nhappy days\njours heureux\n", $this->database->fetchOne('SELECT name_key FROM puzzle_box WHERE id = :id', ['id' => $boxId]));
        $store("\nhappy\n");
        self::assertSame([$boxId], $rebuilt());

        $this->expectException(InvalidPuzzleBox::class);
        $edit(new PuzzleNames(array_map(static fn (int $number): PuzzleName => new PuzzleName('Name ' . $number, null), range(1, 21))));
    }

    public function testOneBoxBecomesTwo(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [new PuzzleBoxPlace(self::A, 'One'), self::B, new PuzzleBoxPlace(self::C, 'Three'), self::D], eans: ['4005556174904']);
        $newBoxId = Uuid::uuid7();

        $this->messageBus->dispatch(new SplitPuzzleBox($boxId, $newBoxId, PlayerFixture::PLAYER_ADMIN, 'The other one', [self::D, self::A]));
        $this->entityManager->clear();

        self::assertSame([[self::B, null, false], [self::C, 'Three', false]], $this->placesOf($boxId));
        self::assertSame([[self::A, 'One', false], [self::D, null, false]], $this->placesOf($newBoxId->toString()));
        self::assertSame(2, $this->boxes->get($boxId)->puzzlesCount);
        self::assertSame('4005556174904', $this->boxes->get($newBoxId->toString())->ean);

        $this->expectException(InvalidPuzzleBox::class);
        $this->messageBus->dispatch(new SplitPuzzleBox($boxId, Uuid::uuid7(), PlayerFixture::PLAYER_ADMIN, 'Too small', [self::B]));
    }

    public function testUndoingABoxLeavesThePuzzlesAlone(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, new PuzzleBoxPlace(self::B, 'Day 2')]);
        $puzzles = $this->rows('puzzle');

        $this->messageBus->dispatch(new DeletePuzzleBox($boxId, PlayerFixture::PLAYER_ADMIN));

        self::assertSame(0, $this->rows('puzzle_box'));
        self::assertSame(0, $this->rows('puzzle_box_item'));
        self::assertSame($puzzles, $this->rows('puzzle'));
        $places = $this->decision(PuzzleModerationAction::BoxDeleted)->details['places'] ?? null;
        self::assertIsArray($places);
        self::assertSame(['Day 2'], array_values(array_filter(array_column($places, 'label'))), 'the log can put it together again');

        $this->entityManager->clear();
        $this->expectException(PuzzleBoxNotFound::class);
        $this->messageBus->dispatch(new DeletePuzzleBox($boxId, PlayerFixture::PLAYER_ADMIN));
    }

    public function testSeparateBoxesAreRememberedPerGroup(): void
    {
        $separate = fn (string ...$puzzleIds) => $this->messageBus->dispatch(new ConfirmSeparatePuzzleBoxes(Uuid::uuid7(), PlayerFixture::PLAYER_ADMIN, array_values($puzzleIds)));

        $separate(self::A, self::B, self::C);
        $separate(self::C, self::A);
        self::assertSame(1, $this->rows('puzzle_box_separation'), 'a part of a decided group is decided');
        $separate(self::A, self::D);
        self::assertSame(2, $this->rows('puzzle_box_separation'), 'another puzzle is another question');

        PuzzleBoxSeeding::box($this->messageBus, [self::B, self::C]);
        $this->expectException(InvalidPuzzleBox::class);
        $separate(self::B, self::C, self::D);
    }

    /**
     * @return list<array{string, null|string, bool}>
     */
    private function placesOf(string $boxId): array
    {
        $places = [];

        foreach ($this->boxes->itemsOf($this->boxes->get($boxId)) as $item) {
            $places[] = [$item->puzzle->id->toString(), $item->label, $item->wholeAsOne];
        }

        return $places;
    }

    private function decision(PuzzleModerationAction $action): PuzzleModerationDecision
    {
        $decision = $this->entityManager->getRepository(PuzzleModerationDecision::class)->findOneBy(['action' => $action]);
        self::assertNotNull($decision);

        return $decision;
    }

    private function ean(string $puzzleId, string $ean): void
    {
        $this->database->executeStatement('UPDATE puzzle SET ean = :ean WHERE id = :id', ['ean' => $ean, 'id' => $puzzleId]);
    }

    private function rows(string $table, string $where = 'true'): int
    {
        $count = $this->database->fetchOne("SELECT COUNT(*) FROM $table WHERE $where");
        self::assertIsInt($count);

        return $count;
    }
}
