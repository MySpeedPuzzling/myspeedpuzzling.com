<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetOrganizationLoanHistory;
use SpeedPuzzling\Web\Results\OrganizationLending\PastLoan;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * What the hand-overs of an organization say about who had a puzzle, and what they can not say
 * (docs/features/collections/organization-collections.md O28). Each step is written as the handlers write it.
 */
final class GetOrganizationLoanHistoryTest extends KernelTestCase
{
    private const string ORGANIZATION = OrganizationFixture::ORGANIZATION_RIVERBEND;
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string OTHER_COLLECTION = CollectionFixture::COLLECTION_FAVORITES;
    private const string LIBRARIAN = PlayerFixture::PLAYER_REGULAR;
    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_04;
    private const string OTHER_PUZZLE = PuzzleFixture::PUZZLE_3000;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database()->executeStatement('UPDATE collection SET organization_id = :org WHERE id IN (:a, :b)', ['org' => self::ORGANIZATION, 'a' => self::COLLECTION, 'b' => self::OTHER_COLLECTION]);
    }

    public function testLentPassedOnAndReturned(): void
    {
        $this->step('initial_lend', null, 'Numbat', 30);
        $this->step('pass', 'Numbat', 'Quokka', 20);
        $this->step('return', 'Quokka', null, 5);

        self::assertSame(['Quokka: 20 to 5', 'Numbat: 30 to 20'], $this->history());
        self::assertSame([self::PUZZLE => 2], $this->query()->times(self::ORGANIZATION, null));
    }

    /**
     * Handed on from the second collection that holds the puzzle: the same person gave it back all the same
     */
    public function testPassedOnFromASecondCollection(): void
    {
        $this->step('initial_lend', null, 'Numbat', 30, self::COLLECTION);
        $this->step('pass', 'Numbat', 'Quokka', 20, self::OTHER_COLLECTION);
        $this->step('return', 'Quokka', null, 5, self::OTHER_COLLECTION);

        self::assertSame(['Quokka: 20 to 5', 'Numbat: 30 to 20'], $this->history());

        // Whoever looks after the first one reads its own part, with its end
        $this->looksAfter(self::COLLECTION);
        self::assertSame(['Numbat: 30 to 20'], $this->history(self::LIBRARIAN));
        self::assertSame([self::PUZZLE => 1], $this->query()->times(self::ORGANIZATION, self::LIBRARIAN));
    }

    public function testStillOut(): void
    {
        $loan = $this->openLoan('Numbat', 10);
        $this->step('initial_lend', null, 'Numbat', 10, loanId: $loan);

        self::assertSame(['Numbat: 10, out'], $this->history());
    }

    /**
     * Lent by the holder before the organization had the collection: the loan knows its start, the return does not
     */
    public function testLentBeforeTheOrganizationHadIt(): void
    {
        $loan = $this->openLoan('Numbat', 40);
        self::assertSame(['Numbat: 40, out'], $this->history());

        $this->database()->delete('lent_puzzle', ['id' => $loan]);
        $this->step('return', 'Numbat', null, 5);
        self::assertSame(['Numbat: ? to 5'], $this->history());

        // Passed on instead: who got it has a start
        $this->step('pass', 'Wombat', 'Quokka', 4, puzzleId: self::OTHER_PUZZLE);
        self::assertSame(['Quokka: 4, not recorded', 'Wombat: ? to 4', 'Numbat: ? to 5'], $this->history());
        self::assertSame([self::OTHER_PUZZLE => 2, self::PUZZLE => 1], $this->timesByPuzzle());
    }

    /**
     * The collection left the organization while the puzzle was out, came back later, and the same person borrowed it again
     */
    public function testAReturnNobodyRecorded(): void
    {
        $this->step('initial_lend', null, 'Numbat', 30);
        $this->step('initial_lend', null, 'Numbat', 10);
        $this->step('return', 'Numbat', null, 2);

        self::assertSame(['Numbat: 10 to 2', 'Numbat: 30, not recorded'], $this->history());
    }

    /**
     * The steps of two catalogue entries that were merged stand between one another: no end is guessed
     */
    public function testStepsOfTwoMergedPuzzles(): void
    {
        $this->step('initial_lend', null, 'Numbat', 30);
        $this->step('initial_lend', null, 'Quokka', 25);
        $this->step('return', 'Numbat', null, 20);
        $this->step('return', 'Quokka', null, 15);

        self::assertSame(['Quokka: ? to 15', 'Numbat: ? to 20', 'Quokka: 25, not recorded', 'Numbat: 30, not recorded'], $this->history());
    }

    /**
     * A deleted account leaves nobody on both steps (DeletePlayerHandler): the dates still belong together
     */
    public function testADeletedAccount(): void
    {
        $this->step('initial_lend', null, null, 30);
        $this->step('return', null, null, 20);

        self::assertSame(['former: 30 to 20'], $this->history());
    }

    public function testALibrarianReadsTheirCollectionsAndNoPrivateName(): void
    {
        $this->looksAfter(self::COLLECTION);
        $this->step('initial_lend', null, PlayerFixture::PLAYER_PRIVATE, 30, self::COLLECTION);
        $this->step('return', PlayerFixture::PLAYER_PRIVATE, null, 25, self::COLLECTION);
        $this->step('initial_lend', null, 'Wombat', 20, self::OTHER_COLLECTION, self::OTHER_PUZZLE);
        // From before the hand-overs kept their collection
        $this->step('initial_lend', null, 'Echidna', 50, null);
        $this->step('return', 'Echidna', null, 40, null);

        self::assertSame(['unnamed: 30 to 25'], $this->history(self::LIBRARIAN));
        self::assertCount(3, $this->history());
        self::assertNotContains('unnamed: 30 to 25', $this->history());

        // The holder took the collection back: its loans are no business of the organization's librarian any more
        $this->database()->update('collection', ['organization_id' => null], ['id' => self::COLLECTION]);
        self::assertSame([], $this->history(self::LIBRARIAN));
    }

    public function testOneCollectionAndPages(): void
    {
        for ($i = 0; $i < GetOrganizationLoanHistory::PER_PAGE; $i++) {
            $this->step('initial_lend', null, 'Numbat', 200 - $i, self::COLLECTION);
        }

        $this->step('initial_lend', null, 'Wombat', 300, self::OTHER_COLLECTION, self::OTHER_PUZZLE);

        $first = $this->query()->page(self::ORGANIZATION, null, null, 1);
        self::assertCount(GetOrganizationLoanHistory::PER_PAGE, $first->loans);
        self::assertSame(GetOrganizationLoanHistory::PER_PAGE + 1, $first->total);
        self::assertSame('Wombat', $this->query()->page(self::ORGANIZATION, null, null, 2)->loans[0]->borrowerName);
        self::assertSame(1, $this->query()->page(self::ORGANIZATION, null, self::OTHER_COLLECTION, 1)->total);
    }

    /**
     * @return list<string> "who: days ago of the start to days ago of the end", as the page and the windows of the puzzles list them
     */
    private function history(null|string $librarianId = null): array
    {
        $page = $this->query()->page(self::ORGANIZATION, $librarianId, null, 1);
        self::assertSame(count($page->loans), $page->total);

        // The number on a card is the number of rows behind it
        foreach ($this->query()->times(self::ORGANIZATION, $librarianId) as $puzzleId => $times) {
            self::assertSame($times, $this->query()->ofPuzzle(self::ORGANIZATION, $librarianId, $puzzleId)->total);
        }

        $ago = static fn (null|\DateTimeImmutable $day): string => $day === null ? '?' : (string) TestClock::now()->diff($day)->days;

        return array_map(static function (PastLoan $loan) use ($ago): string {
            $who = $loan->isFormer ? 'former' : $loan->borrowerName ?? 'unnamed';

            return $who . ': ' . $ago($loan->since) . match (true) {
                $loan->isOut => ', out',
                $loan->until === null => ', not recorded',
                default => ' to ' . $ago($loan->until),
            };
        }, $page->loans);
    }

    /**
     * @return array<string, int>
     */
    private function timesByPuzzle(): array
    {
        $times = $this->query()->times(self::ORGANIZATION, null);
        arsort($times);

        return $times;
    }

    /**
     * @param null|string $from a player's id or a typed name, null = the organization, or nobody any more
     */
    private function step(string $type, null|string $from, null|string $to, int $daysAgo, null|string $collectionId = self::COLLECTION, string $puzzleId = self::PUZZLE, null|string $loanId = null): void
    {
        $this->database()->insert('lent_puzzle_transfer', [
            'id' => Uuid::uuid7()->toString(),
            'lent_puzzle_id' => $loanId,
            'puzzle_id' => $puzzleId,
            'organization_id' => self::ORGANIZATION,
            'collection_id' => $collectionId,
            'transfer_type' => $type,
            'transferred_at' => TestClock::now()->modify("-{$daysAgo} days")->format('Y-m-d H:i:s'),
            ...self::person('from', $from),
            ...self::person('to', $to),
        ]);
    }

    private function openLoan(string $holder, int $daysAgo): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database()->insert('lent_puzzle', [
            'id' => $id,
            'puzzle_id' => self::PUZZLE,
            'organization_id' => self::ORGANIZATION,
            'collection_id' => self::COLLECTION,
            'current_holder_name' => $holder,
            'lent_at' => TestClock::now()->modify("-{$daysAgo} days")->format('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    private function looksAfter(string $collectionId): void
    {
        $this->database()->insert('collection_librarian', ['id' => Uuid::uuid7()->toString(), 'collection_id' => $collectionId, 'player_id' => self::LIBRARIAN, 'added_at' => TestClock::sqlParameter()]);
    }

    /**
     * @return array<string, null|string>
     */
    private static function person(string $side, null|string $who): array
    {
        return $who !== null && Uuid::isValid($who) ? [$side . '_player_id' => $who] : [$side . '_player_name' => $who];
    }

    private function query(): GetOrganizationLoanHistory
    {
        return self::getContainer()->get(GetOrganizationLoanHistory::class);
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
