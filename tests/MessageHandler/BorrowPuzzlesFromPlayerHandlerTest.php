<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Exceptions\MultiscanBatchRejected;
use SpeedPuzzling\Web\Message\BorrowPuzzleFromPlayer;
use SpeedPuzzling\Web\Message\BorrowPuzzlesFromPlayer;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

final class BorrowPuzzlesFromPlayerHandlerTest extends KernelTestCase
{
    private const array PUZZLES = [PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_9000];

    private MessageBusInterface $messageBus;
    private GetUserPuzzleStatuses $statuses;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->statuses = self::getContainer()->get(GetUserPuzzleStatuses::class);
    }

    public function testRecordsEveryPuzzleAsBorrowedFromARegisteredPlayer(): void
    {
        $this->messageBus->dispatch(new BorrowPuzzlesFromPlayer(
            borrowerPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            puzzleIds: [PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_9000],
            ownerPlayerId: PlayerFixture::PLAYER_WITH_FAVORITES,
        ));

        $this->statuses->reset();
        $statuses = $this->statuses->byPlayerId(PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertArrayHasKey(PuzzleFixture::PUZZLE_6000, $statuses->borrowedPuzzleIds);
        self::assertArrayHasKey(PuzzleFixture::PUZZLE_9000, $statuses->borrowedPuzzleIds);
        self::assertSame(PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $statuses->borrowedFromNames[PuzzleFixture::PUZZLE_6000]);
    }

    public function testAlreadyBorrowedPuzzleRejectsTheBatch(): void
    {
        try {
            $this->messageBus->dispatch(new BorrowPuzzlesFromPlayer(
                borrowerPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
                // PUZZLE_1500_02 is already borrowed from PLAYER_REGULAR (LENT_05)
                puzzleIds: [PuzzleFixture::PUZZLE_1500_02],
                ownerName: 'Somebody',
            ));
            self::fail('Expected MultiscanBatchRejected');
        } catch (HandlerFailedException $e) {
            $previous = $e->getPrevious();
            self::assertInstanceOf(MultiscanBatchRejected::class, $previous);
            self::assertSame('already_borrowed', $previous->reason);
        }
    }

    #[TestWith([false], 'one at a time')]
    #[TestWith([true], 'several at once')]
    public function testTwoPlayersWithTheSameTypedNameEachKeepTheirOwnLoan(bool $atOnce): void
    {
        $notifications = $this->notifications();

        foreach ([PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_REGULAR] as $borrower) {
            $this->borrowFrom('Mum', $borrower, $atOnce);
        }

        $expected = [];

        foreach (self::PUZZLES as $puzzleId) {
            foreach ([PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_REGULAR] as $borrower) {
                $expected[] = "{$puzzleId} from Mum at {$borrower}";
            }
        }

        self::assertEqualsCanonicalizing($expected, $this->loans());
        self::assertSame(['initial_lend' => 4], $this->transfers());
        self::assertSame($notifications, $this->notifications(), 'Nobody hears of a stranger');
    }

    public function testTheSamePlayerWritingItDownAgainHasOneLoan(): void
    {
        $this->borrowFrom('Mum', PlayerFixture::PLAYER_REGULAR, false);
        $this->borrowFrom('Mum', PlayerFixture::PLAYER_WITH_STRIPE, false);
        $this->borrowFrom('Mum', PlayerFixture::PLAYER_WITH_STRIPE, false);

        self::assertCount(4, $this->loans());
        self::assertSame(['initial_lend' => 4, 'pass' => 2], $this->transfers());
    }

    public function testUpperAndLowerCaseAreTwoNames(): void
    {
        $this->borrowFrom('Mum', PlayerFixture::PLAYER_WITH_STRIPE, false);
        $this->borrowFrom('mum', PlayerFixture::PLAYER_WITH_STRIPE, false);

        self::assertCount(4, $this->loans());
        self::assertSame(['initial_lend' => 4], $this->transfers());
    }

    private function borrowFrom(string $name, string $borrower, bool $atOnce): void
    {
        if ($atOnce) {
            $this->messageBus->dispatch(new BorrowPuzzlesFromPlayer(borrowerPlayerId: $borrower, puzzleIds: self::PUZZLES, ownerName: $name));

            return;
        }

        foreach (self::PUZZLES as $puzzleId) {
            $this->messageBus->dispatch(new BorrowPuzzleFromPlayer(borrowerPlayerId: $borrower, puzzleId: $puzzleId, ownerName: $name));
        }
    }

    /**
     * @return list<mixed>
     */
    private function loans(): array
    {
        return self::getContainer()->get(Connection::class)->fetchFirstColumn(
            "SELECT concat(puzzle_id, ' from ', owner_name, ' at ', current_holder_player_id) FROM lent_puzzle WHERE LOWER(owner_name) = 'mum' AND puzzle_id IN (:puzzles)",
            ['puzzles' => self::PUZZLES],
            ['puzzles' => ArrayParameterType::STRING],
        );
    }

    /**
     * @return array<mixed>
     */
    private function transfers(): array
    {
        return self::getContainer()->get(Connection::class)->fetchAllKeyValue(
            "SELECT transfer_type, COUNT(*) FROM lent_puzzle_transfer WHERE LOWER(owner_name) = 'mum' AND puzzle_id IN (:puzzles) GROUP BY transfer_type ORDER BY transfer_type",
            ['puzzles' => self::PUZZLES],
            ['puzzles' => ArrayParameterType::STRING],
        );
    }

    private function notifications(): mixed
    {
        return self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM notification');
    }
}
