<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OrganizationCollectionNotPossible;
use SpeedPuzzling\Web\Message\AddCollectionLibrarian;
use SpeedPuzzling\Web\Message\AddOrganizationMaintainer;
use SpeedPuzzling\Web\Message\AttachCollectionToOrganization;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DetachCollectionFromOrganization;
use SpeedPuzzling\Web\Message\EditCollection;
use SpeedPuzzling\Web\Message\EditOrganization;
use SpeedPuzzling\Web\Message\HandOverOrganizationCollection;
use SpeedPuzzling\Web\Message\LendOrganizationPuzzles;
use SpeedPuzzling\Web\Message\RemoveCollectionLibrarian;
use SpeedPuzzling\Web\Message\RemoveOrganizationMaintainer;
use SpeedPuzzling\Web\Message\StopLookingAfterCollection;
use SpeedPuzzling\Web\Query\GetBorrowCandidates;
use SpeedPuzzling\Web\Repository\CollectionRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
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
        $admin = $this->entryOf(PlayerFixture::PLAYER_ADMIN);
        $this->refused(new RemoveCollectionLibrarian(self::LIBRARIAN, self::COLLECTION, $admin));
        $this->messageBus->dispatch(new StopLookingAfterCollection(self::LIBRARIAN, self::COLLECTION));
        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->librarians());
        $this->refused(new StopLookingAfterCollection(self::LIBRARIAN, self::COLLECTION));

        // The team takes an entry off the collection it is on, never through another one
        $this->refused(new RemoveCollectionLibrarian(self::MAINTAINER, self::OTHER_COLLECTION, $admin));
        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->librarians());
        $this->messageBus->dispatch(new RemoveCollectionLibrarian(self::MAINTAINER, self::COLLECTION, $admin));
        self::assertSame([], $this->librarians());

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

    /**
     * The form leaves the fields out - a message sent past it changes nothing more
     */
    public function testALibrarianNeverChangesWhoSeesTheCollectionOrWhatItIs(): void
    {
        $this->database->executeStatement("UPDATE collection SET visibility = 'private' WHERE id = :id", ['id' => self::COLLECTION]);
        $edit = static fn (string $who, string $name): EditCollection => new EditCollection(self::COLLECTION, $who, $name, null, CollectionVisibility::Public, CollectionType::Owned, null, null);
        $stored = fn (): array|false => $this->database->fetchAssociative('SELECT name, visibility FROM collection WHERE id = :id', ['id' => self::COLLECTION]);

        $this->messageBus->dispatch(new AddCollectionLibrarian(self::HOLDER, self::COLLECTION, self::LIBRARIAN));
        $this->messageBus->dispatch($edit(self::LIBRARIAN, 'Shelf by the door'));
        self::assertSame(['name' => 'Shelf by the door', 'visibility' => 'private'], $stored());

        $this->messageBus->dispatch($edit(self::MAINTAINER, 'Shelf by the window'));
        self::assertSame(['name' => 'Shelf by the window', 'visibility' => 'public'], $stored());
    }

    /**
     * Like the team, they lend it themselves - of the organization's other collections they ask as anybody else
     */
    public function testALibrarianIsNotOfferedToAskForWhatTheyLookAfter(): void
    {
        $this->database->executeStatement("UPDATE collection SET visibility = 'public' WHERE id = :id", ['id' => self::COLLECTION]);
        $candidates = fn (): int => count(self::getContainer()->get(GetBorrowCandidates::class)->fromOrganizations(self::LIBRARIAN, [PuzzleFixture::PUZZLE_1000_04]));
        self::assertSame(1, $candidates());

        $this->messageBus->dispatch(new AddCollectionLibrarian(self::HOLDER, self::OTHER_COLLECTION, self::LIBRARIAN));
        self::assertSame(1, $candidates());

        $this->messageBus->dispatch(new AddCollectionLibrarian(self::HOLDER, self::COLLECTION, self::LIBRARIAN));
        self::assertSame(0, $candidates());
    }

    /**
     * Kept, the row would give the rights back the day they leave the team
     */
    #[DataProvider('provideWaysToJoinTheTeam')]
    public function testWhoJoinsTheTeamIsNoLibrarianAnyMore(object $joins): void
    {
        $this->messageBus->dispatch(new AddCollectionLibrarian(self::HOLDER, self::COLLECTION, self::LIBRARIAN));
        $this->messageBus->dispatch(new AddCollectionLibrarian(self::HOLDER, self::OTHER_COLLECTION, self::LIBRARIAN));
        $this->messageBus->dispatch(new AddCollectionLibrarian(self::HOLDER, self::COLLECTION, PlayerFixture::PLAYER_ADMIN));

        $this->messageBus->dispatch($joins);
        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->librarians());

        $this->messageBus->dispatch(new RemoveOrganizationMaintainer(self::ORGANIZATION, self::LIBRARIAN));
        self::assertSame(0, $this->database->fetchOne('SELECT COUNT(*) FROM collection_librarian WHERE player_id = :id', ['id' => self::LIBRARIAN]));
        $this->refused(new LendOrganizationPuzzles(self::LIBRARIAN, self::ORGANIZATION, [PuzzleFixture::PUZZLE_1000_04], borrowerName: 'Wanda', collectionId: self::COLLECTION));
    }

    /**
     * @return iterable<string, array{object}>
     */
    public static function provideWaysToJoinTheTeam(): iterable
    {
        yield 'added as a maintainer' => [new AddOrganizationMaintainer(self::ORGANIZATION, self::LIBRARIAN)];
        yield 'on the organization form' => [new EditOrganization(
            organizationId: self::ORGANIZATION,
            name: OrganizationFixture::ORGANIZATION_RIVERBEND_NAME,
            shortName: null,
            about: null,
            website: null,
            socialLinks: [],
            countryCode: null,
            region: null,
            kind: null,
            logo: null,
            maintainerIds: [self::MAINTAINER, self::LIBRARIAN],
        )];
    }

    public function testTheCollectionThatLeftWhileTheTeamWasChoosingGetsNoLibrarian(): void
    {
        // Loaded by the page before a teammate detached it in another request
        self::getContainer()->get(CollectionRepository::class)->get(self::COLLECTION);
        $this->database->executeStatement('UPDATE collection SET organization_id = NULL WHERE id = :id', ['id' => self::COLLECTION]);

        $this->refused(new AddCollectionLibrarian(self::HOLDER, self::COLLECTION, self::LIBRARIAN));
        self::assertSame([], $this->librarians());
    }

    public function testAttachingStartsWithoutLibrarians(): void
    {
        $this->database->executeStatement('UPDATE collection SET organization_id = NULL WHERE id = :id', ['id' => self::COLLECTION]);
        $this->database->insert('collection_librarian', ['id' => Uuid::uuid7()->toString(), 'collection_id' => self::COLLECTION, 'player_id' => self::LIBRARIAN, 'added_at' => TestClock::sqlParameter()]);

        $this->messageBus->dispatch(new AttachCollectionToOrganization(self::HOLDER, self::COLLECTION, self::ORGANIZATION));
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

    private function entryOf(string $playerId): string
    {
        $id = $this->database->fetchOne('SELECT id FROM collection_librarian WHERE collection_id = :collection AND player_id = :player', ['collection' => self::COLLECTION, 'player' => $playerId]);
        self::assertIsString($id);

        return $id;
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
