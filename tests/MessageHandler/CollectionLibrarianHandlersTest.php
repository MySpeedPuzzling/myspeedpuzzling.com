<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationCollectionNotPossible;
use SpeedPuzzling\Web\Message\AddCollectionLibrarian;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DetachCollectionFromOrganization;
use SpeedPuzzling\Web\Message\HandOverOrganizationCollection;
use SpeedPuzzling\Web\Message\LendOrganizationPuzzles;
use SpeedPuzzling\Web\Message\RemoveCollectionLibrarian;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Who chooses librarians, and what becomes of them when the collection or the account goes
 * (docs/features/collections/organization-collections.md O23). What a librarian may do: CollectionLibrariansTest.
 */
final class CollectionLibrarianHandlersTest extends KernelTestCase
{
    private const string ORGANIZATION = OrganizationFixture::ORGANIZATION_RIVERBEND;
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string OTHER_COLLECTION = CollectionFixture::COLLECTION_FAVORITES;
    private const string HOLDER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string MAINTAINER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string LIBRARIAN = PlayerFixture::PLAYER_REGULAR;

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->executeStatement('UPDATE collection SET organization_id = :org WHERE id IN (:a, :b)', ['org' => self::ORGANIZATION, 'a' => self::COLLECTION, 'b' => self::OTHER_COLLECTION]);
    }

    public function testOnlyTheTeamChoosesAndOnlyPeopleOutsideIt(): void
    {
        $this->refused(new AddCollectionLibrarian(self::LIBRARIAN, self::COLLECTION, self::LIBRARIAN));

        $this->messageBus->dispatch(new AddCollectionLibrarian(self::MAINTAINER, self::COLLECTION, self::LIBRARIAN));
        $this->messageBus->dispatch(new AddCollectionLibrarian(self::HOLDER, self::COLLECTION, self::LIBRARIAN));
        self::assertSame([self::LIBRARIAN], $this->librarians());

        // A librarian chooses nobody and takes nobody off - themselves they may
        $this->refused(new AddCollectionLibrarian(self::LIBRARIAN, self::COLLECTION, PlayerFixture::PLAYER_ADMIN));
        $this->messageBus->dispatch(new AddCollectionLibrarian(self::MAINTAINER, self::COLLECTION, PlayerFixture::PLAYER_ADMIN));
        $this->refused(new RemoveCollectionLibrarian(self::LIBRARIAN, self::COLLECTION, PlayerFixture::PLAYER_ADMIN));
        $this->messageBus->dispatch(new RemoveCollectionLibrarian(self::LIBRARIAN, self::COLLECTION, self::LIBRARIAN));
        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->librarians());

        try {
            $this->messageBus->dispatch(new AddCollectionLibrarian(self::HOLDER, self::COLLECTION, self::MAINTAINER));
            self::fail('Somebody on the team became a librarian.');
        } catch (OrganizationCollectionNotPossible $refused) {
            self::assertSame('on_team_already', $refused->reason);
        }

        // A player's own collection has none
        $this->database->executeStatement('UPDATE collection SET organization_id = NULL WHERE id = :id', ['id' => self::OTHER_COLLECTION]);
        $this->refused(new AddCollectionLibrarian(self::MAINTAINER, self::OTHER_COLLECTION, self::LIBRARIAN));
    }

    public function testALibrarianLendsOnlyFromTheirCollection(): void
    {
        $this->messageBus->dispatch(new AddCollectionLibrarian(self::HOLDER, self::OTHER_COLLECTION, self::LIBRARIAN));
        $lend = static fn (null|string $from): LendOrganizationPuzzles => new LendOrganizationPuzzles(self::LIBRARIAN, self::ORGANIZATION, [PuzzleFixture::PUZZLE_1000_04], borrowerName: 'Wanda', collectionId: $from);

        $this->refused($lend(null));
        $this->refused($lend(self::COLLECTION));

        // Named from their own collection the puzzle is not in - it is only on the club's other shelf
        try {
            $this->messageBus->dispatch($lend(self::OTHER_COLLECTION));
            self::fail('A librarian lent a puzzle of another collection.');
        } catch (OrganizationCollectionNotPossible $refused) {
            self::assertSame('not_on_shelf', $refused->reason);
        }
    }

    public function testLibrariansStayWithAHandOverAndGoWhenTheCollectionLeavesTheOrganizationOrTheAccountGoes(): void
    {
        $this->messageBus->dispatch(new AddCollectionLibrarian(self::HOLDER, self::COLLECTION, self::LIBRARIAN));
        $this->messageBus->dispatch(new AddCollectionLibrarian(self::HOLDER, self::COLLECTION, PlayerFixture::PLAYER_ADMIN));

        $this->messageBus->dispatch(new HandOverOrganizationCollection(self::HOLDER, self::COLLECTION, self::MAINTAINER));
        self::assertCount(2, $this->librarians());

        // As in another request: nothing of the hand-over is loaded any more
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new DeletePlayer(self::LIBRARIAN));
        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->librarians());

        $this->messageBus->dispatch(new DetachCollectionFromOrganization(self::MAINTAINER, self::COLLECTION));
        self::assertSame([], $this->librarians());
    }

    private function refused(object $message): void
    {
        $refusal = null;

        try {
            $this->messageBus->dispatch($message);
        } catch (\Throwable $refusal) {
        }

        self::assertInstanceOf(CollectionNotFound::class, $refusal, $message::class . ' was not refused.');
    }

    /**
     * @return list<string>
     */
    private function librarians(): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn('SELECT player_id FROM collection_librarian WHERE collection_id = :id ORDER BY player_id', ['id' => self::COLLECTION]);

        return $ids;
    }
}
