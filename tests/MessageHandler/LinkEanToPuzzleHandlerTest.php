<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Exceptions\EanAlreadyAssigned;
use SpeedPuzzling\Web\Exceptions\InvalidEan;
use SpeedPuzzling\Web\Exceptions\TooManyWaitingSuggestions;
use SpeedPuzzling\Web\Message\LinkEanToPuzzle;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

final class LinkEanToPuzzleHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private PuzzleRepository $puzzles;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->puzzles = self::getContainer()->get(PuzzleRepository::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testPuzzleWithoutCodeGetsItImmediatelyWithAnApprovedAuditRow(): void
    {
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_UNKNOWN));

        self::assertSame(PuzzleFixture::EAN_UNKNOWN, $this->puzzles->get(PuzzleFixture::PUZZLE_9000)->ean);
        self::assertSame("\ne:" . PuzzleFixture::EAN_UNKNOWN . "\n", $this->puzzles->get(PuzzleFixture::PUZZLE_9000)->searchCodes);

        $audit = $this->database->fetchAssociative(
            'SELECT status, proposed_ean, original_ean, reporter_id, reviewed_by_id FROM puzzle_change_request WHERE puzzle_id = :id AND proposed_ean = :ean',
            ['id' => PuzzleFixture::PUZZLE_9000, 'ean' => PuzzleFixture::EAN_UNKNOWN],
        );

        self::assertIsArray($audit);
        self::assertSame('approved', $audit['status']);
        self::assertNull($audit['original_ean']);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $audit['reporter_id']);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $audit['reviewed_by_id']);

        // Idempotent: the same link again changes nothing and adds no second row
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_UNKNOWN));
        $count = $this->database->fetchOne('SELECT count(*)::text FROM puzzle_change_request WHERE puzzle_id = :id', ['id' => PuzzleFixture::PUZZLE_9000]);
        self::assertSame('1', $count);
    }

    public function testAPlaceholderIsReplacedAndKeptInTheAuditTheBrandCodesUntouched(): void
    {
        $this->database->executeStatement(
            "UPDATE puzzle SET ean = '-', identification_number = 'Clementoni' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_9000],
        );

        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_UNKNOWN));

        $puzzle = $this->database->fetchAssociative('SELECT ean, identification_number FROM puzzle WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_9000]);
        self::assertSame(['ean' => PuzzleFixture::EAN_UNKNOWN, 'identification_number' => 'Clementoni'], $puzzle);
        self::assertSame('-', $this->database->fetchOne(
            'SELECT original_ean FROM puzzle_change_request WHERE puzzle_id = :id AND proposed_ean = :ean',
            ['id' => PuzzleFixture::PUZZLE_9000, 'ean' => PuzzleFixture::EAN_UNKNOWN],
        ));
    }

    public function testWhoSuggestedTheCodeFirstWasRightToo(): void
    {
        $suggested = new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::EAN_UNKNOWN, proposeOnly: true);
        $this->messageBus->dispatch($suggested);
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_UNKNOWN));

        self::assertSame(PuzzleFixture::EAN_UNKNOWN, $this->puzzles->get(PuzzleFixture::PUZZLE_9000)->ean);

        // Both count, each in their own name - no moderator judged either
        $rows = $this->database->fetchAllAssociative(
            'SELECT status, reporter_id, reviewed_by_id FROM puzzle_change_request WHERE puzzle_id = :id ORDER BY id',
            ['id' => PuzzleFixture::PUZZLE_9000],
        );
        self::assertSame([
            ['status' => 'approved', 'reporter_id' => PlayerFixture::PLAYER_REGULAR, 'reviewed_by_id' => PlayerFixture::PLAYER_REGULAR],
            ['status' => 'approved', 'reporter_id' => PlayerFixture::PLAYER_WITH_STRIPE, 'reviewed_by_id' => PlayerFixture::PLAYER_WITH_STRIPE],
        ], $rows);
        self::assertSame(
            [PlayerFixture::PLAYER_REGULAR],
            $this->database->fetchFirstColumn("SELECT n.player_id FROM notification n JOIN puzzle_change_request r ON r.id = n.target_change_request_id WHERE r.puzzle_id = :id AND n.type = 'PuzzleChangeRequestApproved'", ['id' => PuzzleFixture::PUZZLE_9000]),
        );
    }

    public function testASuggestionAskingForMoreKeepsWaitingAndOnesOwnIsNotCountedTwice(): void
    {
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::EAN_UNKNOWN, proposeOnly: true));
        $this->database->executeStatement("UPDATE puzzle_change_request SET proposed_name = 'Another name' WHERE puzzle_id = :id", ['id' => PuzzleFixture::PUZZLE_9000]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_UNKNOWN));

        self::assertSame(['approved', 'pending'], $this->database->fetchFirstColumn('SELECT status FROM puzzle_change_request WHERE puzzle_id = :id ORDER BY status', ['id' => PuzzleFixture::PUZZLE_9000]));

        // The player suggested it, then scanned the box on the puzzle's page
        $this->database->executeStatement('UPDATE puzzle SET ean = NULL WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_2000]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_2000, PlayerFixture::PLAYER_REGULAR, '4005556777761', proposeOnly: true));
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_2000, PlayerFixture::PLAYER_REGULAR, '4005556777761'));

        self::assertSame(['approved'], $this->database->fetchFirstColumn("SELECT status FROM puzzle_change_request WHERE puzzle_id = :id AND proposed_ean = '4005556777761'", ['id' => PuzzleFixture::PUZZLE_2000]));
    }

    public function testPuzzleWithADifferentCodeOnlyGetsAPendingProposalOfTheUnion(): void
    {
        // PUZZLE_300 carries EAN_PUZZLE_300; a second edition code is proposed, not written
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_300, PlayerFixture::PLAYER_WITH_STRIPE, '4005556777761'));
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_300, PlayerFixture::PLAYER_WITH_STRIPE, '4005556777761'));

        self::assertSame(PuzzleFixture::EAN_PUZZLE_300, $this->puzzles->get(PuzzleFixture::PUZZLE_300)->ean);

        $rows = $this->database->fetchAllAssociative(
            'SELECT status, proposed_ean, original_ean FROM puzzle_change_request WHERE puzzle_id = :id',
            ['id' => PuzzleFixture::PUZZLE_300],
        );

        self::assertCount(1, $rows, 'a retry must not queue a second proposal');
        self::assertSame('pending', $rows[0]['status']);
        self::assertSame(PuzzleFixture::EAN_PUZZLE_300 . ', 4005556777761', $rows[0]['proposed_ean']);
        self::assertSame(PuzzleFixture::EAN_PUZZLE_300, $rows[0]['original_ean']);
    }

    public function testCodeOfAnotherPuzzleIsRefusedEvenWhenThatPuzzleIsHidden(): void
    {
        try {
            $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_PUZZLE_2000));
            self::fail('Expected EanAlreadyAssigned');
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf(EanAlreadyAssigned::class, $e->getPrevious());
        }

        // Hide the owner of the code: still refused
        $this->database->executeStatement('UPDATE puzzle SET hide_until = :until WHERE id = :id', ['until' => '2999-01-01 00:00:00', 'id' => PuzzleFixture::PUZZLE_2000]);

        try {
            $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_PUZZLE_2000));
            self::fail('Expected EanAlreadyAssigned');
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf(EanAlreadyAssigned::class, $e->getPrevious());
        } finally {
            $this->database->executeStatement('UPDATE puzzle SET hide_until = NULL WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_2000]);
        }

        self::assertNull($this->puzzles->get(PuzzleFixture::PUZZLE_9000)->ean);
    }

    public function testACodeAnotherPuzzleCarriesIsProposedWhenThePlayerSaysTheBoxIsADifferentPuzzle(): void
    {
        // "Not this puzzle?" in multiscan: PUZZLE_2000 carries the code, the box in hand is PUZZLE_9000
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_PUZZLE_2000, alsoOnOtherPuzzles: true));
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_PUZZLE_2000, alsoOnOtherPuzzles: true));

        self::assertNull($this->puzzles->get(PuzzleFixture::PUZZLE_9000)->ean, 'a shared code is never written at once');

        $rows = $this->database->fetchAllAssociative(
            'SELECT status, proposed_ean FROM puzzle_change_request WHERE puzzle_id = :id',
            ['id' => PuzzleFixture::PUZZLE_9000],
        );

        self::assertSame([['status' => 'pending', 'proposed_ean' => PuzzleFixture::EAN_PUZZLE_2000]], $rows, 'a retry must not queue a second proposal');
    }

    public function testProposeOnlyNeverWritesACode(): void
    {
        // Nobody has the code; PUZZLE_9000 has none, PUZZLE_300 has another one. The same code waits once, whoever sends
        // it - another one waits beside it
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_UNKNOWN, proposeOnly: true));
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_UNKNOWN, proposeOnly: true));
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_300, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_UNKNOWN, proposeOnly: true));
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::EAN_UNKNOWN, proposeOnly: true));
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::EAN_PUZZLE_2000, proposeOnly: true));

        self::assertNull($this->puzzles->get(PuzzleFixture::PUZZLE_9000)->ean);
        self::assertSame(PuzzleFixture::EAN_PUZZLE_300, $this->puzzles->get(PuzzleFixture::PUZZLE_300)->ean);

        $rows = $this->database->fetchAllAssociative(
            'SELECT puzzle_id, status, proposed_ean, reviewed_by_id FROM puzzle_change_request WHERE puzzle_id IN (:none, :other) AND proposed_ean IS NOT NULL ORDER BY submitted_at, id',
            ['none' => PuzzleFixture::PUZZLE_9000, 'other' => PuzzleFixture::PUZZLE_300],
        );

        self::assertSame([
            ['puzzle_id' => PuzzleFixture::PUZZLE_9000, 'status' => 'pending', 'proposed_ean' => PuzzleFixture::EAN_UNKNOWN, 'reviewed_by_id' => null],
            ['puzzle_id' => PuzzleFixture::PUZZLE_300, 'status' => 'pending', 'proposed_ean' => PuzzleFixture::EAN_PUZZLE_300 . ', ' . PuzzleFixture::EAN_UNKNOWN, 'reviewed_by_id' => null],
            ['puzzle_id' => PuzzleFixture::PUZZLE_9000, 'status' => 'pending', 'proposed_ean' => PuzzleFixture::EAN_PUZZLE_2000, 'reviewed_by_id' => null],
        ], $rows);
    }

    public function testNobodyFillsTheQueueWithCodes(): void
    {
        $codes = ['4005556777761', '4005555011897', '4005556123452', '4005556789016', PuzzleFixture::EAN_PUZZLE_2000, PuzzleFixture::EAN_UNKNOWN];

        foreach ($codes as $code) {
            $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_STRIPE, $code, proposeOnly: true));
        }

        self::assertSame(TooManyWaitingSuggestions::MAX, $this->database->fetchOne(
            "SELECT COUNT(*) FROM puzzle_change_request WHERE puzzle_id = :id AND status = 'pending'",
            ['id' => PuzzleFixture::PUZZLE_9000],
        ));
    }

    public function testAWaitingCodeDoesNotHoldUpWritingItToAPuzzleWithoutOne(): void
    {
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::EAN_UNKNOWN, proposeOnly: true));
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_UNKNOWN));

        self::assertSame(PuzzleFixture::EAN_UNKNOWN, $this->puzzles->get(PuzzleFixture::PUZZLE_9000)->ean);
    }

    public function testInvalidCodeIsRefused(): void
    {
        try {
            $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_STRIPE, '4005556123456'));
            self::fail('Expected InvalidEan');
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf(InvalidEan::class, $e->getPrevious());
        }
    }

    public function testTheRavensburgerMisreadIsRefusedLikeInEveryForm(): void
    {
        // 045555011897: Ravensburger's 4005555011897 read without two zeros - its check digit stays valid
        try {
            $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_WITH_STRIPE, '045555011897'));
            self::fail('Expected InvalidEan');
        } catch (HandlerFailedException $e) {
            self::assertInstanceOf(InvalidEan::class, $e->getPrevious());
        }

        self::assertNull($this->puzzles->get(PuzzleFixture::PUZZLE_9000)->ean);
    }

    public function testAWaitingDuplicateReportStopsNoProposedCode(): void
    {
        // PuzzleReportFixture: PUZZLE_500_02 is reported as a duplicate, no EAN of it waits
        $this->messageBus->dispatch(new LinkEanToPuzzle(PuzzleFixture::PUZZLE_500_02, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_UNKNOWN, proposeOnly: true));

        self::assertSame(1, $this->database->fetchOne(
            "SELECT COUNT(*) FROM puzzle_change_request WHERE puzzle_id = :id AND status = 'pending' AND proposed_ean LIKE '%' || :ean",
            ['id' => PuzzleFixture::PUZZLE_500_02, 'ean' => PuzzleFixture::EAN_UNKNOWN],
        ));
    }
}
