<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\EventCollectionEntry;
use SpeedPuzzling\Web\Entity\EventCollectionPerson;
use SpeedPuzzling\Web\Exceptions\EventCollectionAnswersMissing;
use SpeedPuzzling\Web\Exceptions\EventCollectionEntriesLimitReached;
use SpeedPuzzling\Web\Exceptions\EventCollectionEntryNotFound;
use SpeedPuzzling\Web\Exceptions\EventCollectionNotFound;
use SpeedPuzzling\Web\Exceptions\EventCollectionNotOpen;
use SpeedPuzzling\Web\Exceptions\EventCollectionPeopleLimitReached;
use SpeedPuzzling\Web\Exceptions\ReportedContentNotFound;
use SpeedPuzzling\Web\Message\AddPuzzlesToEventCollection;
use SpeedPuzzling\Web\Message\ChooseEventCollectionPeople;
use SpeedPuzzling\Web\Message\ConvertCompetitionToSeries;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\RemoveEventCollectionEntry;
use SpeedPuzzling\Web\Message\RemoveEventCollectionPerson;
use SpeedPuzzling\Web\Message\ReportContent;
use SpeedPuzzling\Web\Message\SaveEventCollection;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\EventCollectionSeeding;
use SpeedPuzzling\Web\Tests\EventPhotoSeeding;
use SpeedPuzzling\Web\Value\ContentReportReason;
use SpeedPuzzling\Web\Value\EventCollectionAdders;
use SpeedPuzzling\Web\Value\EventCollectionHome;
use SpeedPuzzling\Web\Value\EventCollectionViewers;
use SpeedPuzzling\Web\Value\ReportedContentType;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use SpeedPuzzling\Web\Services\EventCollection\EventCollectionAccess;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Throwable;

/**
 * Events' collections, the write side (docs/features/collections/event-collections.md): the organiser's switch with its two
 * answers, adding under the cap and never a secret puzzle, removing, the chosen people, reports, and what an account's
 * deletion and a conversion to a series do with it.
 *
 * The Puzzle Swap Fair: PLAYER_WITH_STRIPE, PLAYER_ADMIN and PLAYER_REGULAR are going; its team = the admin.
 */
final class EventCollectionHandlersTest extends KernelTestCase
{
    private const string EVENT = MarketplaceEventFixture::COMPETITION_SWAP_FAIR;
    private const string ADMIN = PlayerFixture::PLAYER_ADMIN;
    private const string ATTENDEE = PlayerFixture::PLAYER_REGULAR;
    private const string STRANGER = PlayerFixture::PLAYER_WITH_FAVORITES;

    public function testTheTeamTurnsItOnWithBothAnswersOffAndOnAgain(): void
    {
        self::bootKernel();
        $home = EventCollectionHome::competition(self::EVENT);

        // Off before it ever was on: nothing to write
        $this->dispatch(new SaveEventCollection(self::ADMIN, $home, false, null, null));
        self::assertNull($this->row());

        $this->assertRefused(new SaveEventCollection(self::ADMIN, $home, true, EventCollectionAdders::Attendees, null), EventCollectionAnswersMissing::class);
        $this->assertRefused(new SaveEventCollection(self::ADMIN, $home, true, null, EventCollectionViewers::Everybody), EventCollectionAnswersMissing::class);
        $this->assertRefused(new SaveEventCollection(self::STRANGER, $home, true, EventCollectionAdders::Everybody, EventCollectionViewers::Everybody), EventCollectionNotFound::class);
        self::assertNull($this->row());

        $this->dispatch(new SaveEventCollection(self::ADMIN, $home, true, EventCollectionAdders::Attendees, EventCollectionViewers::Everybody));
        $row = $this->row();
        self::assertNotNull($row);
        self::assertSame([true, 'attendees', 'everybody'], [$row['enabled'], $row['who_can_add'], $row['who_can_see']]);

        $entryId = EventCollectionSeeding::entry($this->connection(), $row['id'], self::ATTENDEE, PuzzleFixture::PUZZLE_500_01);
        $this->dispatch(new SaveEventCollection(self::ADMIN, $home, false, null, null));
        self::assertFalse($this->row()['enabled'] ?? null);
        self::assertSame(1, EventCollectionSeeding::entries($this->connection(), $row['id']), 'Turning it off keeps what is in it');
        $this->assertRefused(new AddPuzzlesToEventCollection(self::ATTENDEE, $row['id'], [PuzzleFixture::PUZZLE_500_02]), EventCollectionNotFound::class);

        $this->dispatch(new SaveEventCollection(self::ADMIN, $home, true, EventCollectionAdders::Organisers, EventCollectionViewers::Attendees));
        $again = $this->row();
        self::assertNotNull($again);
        self::assertSame([$row['id'], true, 'organisers', 'attendees'], [$again['id'], $again['enabled'], $again['who_can_add'], $again['who_can_see']], 'The same one comes back');
        self::assertSame($entryId, $this->connection()->fetchOne('SELECT id FROM event_collection_entry WHERE collection_id = :id', ['id' => $row['id']]));
    }

    /**
     * Each "who can add" lets in its people and the team, nobody else
     *
     * @param list<string> $allowed
     */
    #[DataProvider('adders')]
    public function testWhoMayAdd(string $whoCanAdd, array $allowed): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT, $whoCanAdd);
        EventCollectionSeeding::person($connection, $collectionId, PlayerFixture::PLAYER_PRIVATE);

        foreach ([self::ADMIN, self::ATTENDEE, self::STRANGER, PlayerFixture::PLAYER_PRIVATE] as $playerId) {
            $add = new AddPuzzlesToEventCollection($playerId, $collectionId, [PuzzleFixture::PUZZLE_500_01]);

            if (in_array($playerId, $allowed, true)) {
                self::assertSame(1, $this->dispatch($add)->changed);
            } else {
                $this->assertRefused($add, EventCollectionNotOpen::class);
            }
        }

        self::assertSame(count($allowed), EventCollectionSeeding::entries($connection, $collectionId));

        // Over: nobody adds, its team neither
        EventCollectionSeeding::over($connection, self::EVENT);
        $this->assertRefused(new AddPuzzlesToEventCollection(self::ADMIN, $collectionId, [PuzzleFixture::PUZZLE_500_02]), EventCollectionNotOpen::class);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function adders(): iterable
    {
        yield 'organisers' => ['organisers', [self::ADMIN]];
        yield 'chosen people' => ['chosen', [self::ADMIN, PlayerFixture::PLAYER_PRIVATE]];
        yield 'attendees' => ['attendees', [self::ADMIN, self::ATTENDEE]];
        yield 'everybody signed in' => ['everybody', [self::ADMIN, self::ATTENDEE, self::STRANGER, PlayerFixture::PLAYER_PRIVATE]];
    }

    public function testASecretPuzzleAndOneThatIsNotThereAreTheSameAnswerAndAddingChangesNoOwnCollection(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        EventCollectionSeeding::keepSecret($connection, PuzzleFixture::PUZZLE_1000_04);
        $owned = $connection->fetchAllAssociative('SELECT id FROM collection_item WHERE player_id = :player ORDER BY id', ['player' => self::ATTENDEE]);

        $secret = $this->dispatch(new AddPuzzlesToEventCollection(self::ATTENDEE, $collectionId, [PuzzleFixture::PUZZLE_1000_04]));
        $missing = $this->dispatch(new AddPuzzlesToEventCollection(self::ATTENDEE, $collectionId, [Uuid::uuid7()->toString()]));
        $nonsense = $this->dispatch(new AddPuzzlesToEventCollection(self::ATTENDEE, $collectionId, ['nope']));
        self::assertEquals(new SelectedPuzzlesOutcome(changed: 0, alreadyThere: 0, skipped: 1), $secret);
        self::assertEquals($secret, $missing);
        self::assertEquals($secret, $nonsense);
        // Its organisers know it and still can not name it here
        self::assertEquals($secret, $this->dispatch(new AddPuzzlesToEventCollection(self::ADMIN, $collectionId, [PuzzleFixture::PUZZLE_1000_04])));

        $outcome = $this->dispatch(new AddPuzzlesToEventCollection(self::ATTENDEE, $collectionId, [PuzzleFixture::PUZZLE_500_01, strtoupper(PuzzleFixture::PUZZLE_500_01), PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_04]));
        self::assertEquals(new SelectedPuzzlesOutcome(changed: 2, alreadyThere: 0, skipped: 1), $outcome);
        self::assertEquals(new SelectedPuzzlesOutcome(changed: 0, alreadyThere: 1, skipped: 0), $this->dispatch(new AddPuzzlesToEventCollection(self::ATTENDEE, $collectionId, [PuzzleFixture::PUZZLE_500_01])));
        self::assertSame(2, EventCollectionSeeding::entries($connection, $collectionId));
        self::assertSame($owned, $connection->fetchAllAssociative('SELECT id FROM collection_item WHERE player_id = :player ORDER BY id', ['player' => self::ATTENDEE]));
    }

    public function testAPersonAddsAtMostAHundredPuzzles(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        $connection->executeStatement(
            "INSERT INTO puzzle (id, name, pieces_count, approved, is_available, manufacturer_id)
             SELECT gen_random_uuid(), 'Cap ' || n, 500, true, false, (SELECT manufacturer_id FROM puzzle WHERE id = :model) FROM generate_series(1, 99) n",
            ['model' => PuzzleFixture::PUZZLE_500_01],
        );
        $connection->executeStatement(
            "INSERT INTO event_collection_entry (id, collection_id, player_id, puzzle_id, added_at)
             SELECT gen_random_uuid(), :collection, :player, p.id, '2026-10-01' FROM puzzle p WHERE p.name LIKE 'Cap %'",
            ['collection' => $collectionId, 'player' => self::ATTENDEE],
        );

        // All or nothing: the two do not fit, one does
        $this->assertRefused(new AddPuzzlesToEventCollection(self::ATTENDEE, $collectionId, [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02]), EventCollectionEntriesLimitReached::class);
        self::assertSame(1, $this->dispatch(new AddPuzzlesToEventCollection(self::ATTENDEE, $collectionId, [PuzzleFixture::PUZZLE_500_01]))->changed);
        self::assertSame(EventCollectionEntry::MAX_PER_PERSON, EventCollectionSeeding::entries($connection, $collectionId));
        // The cap is each person's own
        self::assertSame(1, $this->dispatch(new AddPuzzlesToEventCollection(self::ADMIN, $collectionId, [PuzzleFixture::PUZZLE_500_02]))->changed);
    }

    public function testOnesOwnEntryIsRemovedAlwaysAnyOfThemByTheTeamAndNobodyElses(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        $mine = EventCollectionSeeding::entry($connection, $collectionId, self::ATTENDEE, PuzzleFixture::PUZZLE_500_01);
        $second = EventCollectionSeeding::entry($connection, $collectionId, self::ATTENDEE, PuzzleFixture::PUZZLE_500_02);

        $this->assertRefused(new RemoveEventCollectionEntry(PlayerFixture::PLAYER_WITH_STRIPE, $mine), EventCollectionEntryNotFound::class);
        $this->dispatch(new RemoveEventCollectionEntry(self::ADMIN, $second));

        // After the event and with the list turned off, too
        EventCollectionSeeding::over($connection, self::EVENT);
        $connection->executeStatement('UPDATE event_collection SET enabled = false');
        $this->dispatch(new RemoveEventCollectionEntry(self::ATTENDEE, $mine));
        self::assertSame(0, EventCollectionSeeding::entries($connection, $collectionId));
        $this->assertRefused(new RemoveEventCollectionEntry(self::ATTENDEE, $mine), EventCollectionEntryNotFound::class);
    }

    public function testTheTeamChoosesPeopleAndTakesThemOff(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT, 'chosen', 'chosen');

        $this->assertRefused(new ChooseEventCollectionPeople(self::ATTENDEE, $collectionId, [self::ATTENDEE]), EventCollectionNotFound::class);
        $this->dispatch(new ChooseEventCollectionPeople(self::ADMIN, $collectionId, [self::STRANGER, strtoupper(self::STRANGER), self::ATTENDEE]));
        $this->dispatch(new ChooseEventCollectionPeople(self::ADMIN, $collectionId, [self::STRANGER]));
        $personId = $connection->fetchOne('SELECT id FROM event_collection_person WHERE player_id = :player', ['player' => self::STRANGER]);
        self::assertIsString($personId);
        self::assertSame(2, $connection->fetchOne('SELECT COUNT(*) FROM event_collection_person'));
        self::assertSame(1, $this->dispatch(new AddPuzzlesToEventCollection(self::STRANGER, $collectionId, [PuzzleFixture::PUZZLE_500_01]))->changed);

        $this->assertRefused(new RemoveEventCollectionPerson(self::STRANGER, $personId), EventCollectionNotFound::class);
        $this->dispatch(new RemoveEventCollectionPerson(self::ADMIN, $personId));
        $this->assertRefused(new AddPuzzlesToEventCollection(self::STRANGER, $collectionId, [PuzzleFixture::PUZZLE_500_02]), EventCollectionNotFound::class);

        // Full
        $connection->executeStatement(
            "INSERT INTO player (id, code, registered_at, name) SELECT gen_random_uuid(), 'ecfull' || n, '2026-01-01', 'Full ' || n FROM generate_series(1, :n) n",
            ['n' => EventCollectionPerson::MAX_PER_COLLECTION - 1],
        );
        $connection->executeStatement(
            "INSERT INTO event_collection_person (id, collection_id, player_id, added_at) SELECT gen_random_uuid(), :collection, id, '2026-01-01' FROM player WHERE code LIKE 'ecfull%'",
            ['collection' => $collectionId],
        );
        $this->assertRefused(new ChooseEventCollectionPeople(self::ADMIN, $collectionId, [self::STRANGER]), EventCollectionPeopleLimitReached::class);
    }

    public function testEverybodySignedInReportsWhatTheySeeAndNothingElse(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        $entryId = EventCollectionSeeding::entry($connection, $collectionId, self::ATTENDEE, PuzzleFixture::PUZZLE_500_01);

        $this->assertRefused($this->report(self::ATTENDEE, $entryId), ReportedContentNotFound::class);
        $this->dispatch($this->report(self::STRANGER, $entryId));
        /** @var array{reported_player_id: string, subject_type: string, subject_id: string} $report */
        $report = $connection->fetchAssociative('SELECT * FROM content_report ORDER BY reported_at DESC LIMIT 1');
        self::assertSame([self::ATTENDEE, 'event_puzzle'], [$report['reported_player_id'], $report['subject_type']]);

        // Not on the list as they see it: nothing to report
        EventPhotoSeeding::block($connection, self::ATTENDEE, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->assertRefused($this->report(PlayerFixture::PLAYER_WITH_STRIPE, $entryId), ReportedContentNotFound::class);
    }

    public function testADeletedAccountTakesItsPuzzlesAndItsPlaceAmongTheChosenWithIt(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        EventCollectionSeeding::entry($connection, $collectionId, self::STRANGER, PuzzleFixture::PUZZLE_500_01);
        EventCollectionSeeding::entry($connection, $collectionId, self::ATTENDEE, PuzzleFixture::PUZZLE_500_01);
        EventCollectionSeeding::person($connection, $collectionId, self::STRANGER);

        $this->dispatch(new DeletePlayer(self::STRANGER));

        self::assertSame([self::ATTENDEE], $connection->fetchFirstColumn('SELECT player_id FROM event_collection_entry'));
        self::assertSame(0, $connection->fetchOne('SELECT COUNT(*) FROM event_collection_person'));
    }

    public function testAnEventThatBecomesASeriesHandsItsListOver(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $connection->executeStatement('DELETE FROM sell_swap_list_item_event WHERE competition_id = :id', ['id' => self::EVENT]);
        $collectionId = EventCollectionSeeding::ofEvent($connection, self::EVENT);
        EventCollectionSeeding::entry($connection, $collectionId, self::ATTENDEE, PuzzleFixture::PUZZLE_500_01);
        $seriesId = Uuid::uuid7();

        $this->dispatch(new ConvertCompetitionToSeries(competitionId: self::EVENT, seriesId: $seriesId, keepAsEdition: false, dropParticipants: true));

        self::assertFalse($connection->fetchOne('SELECT 1 FROM competition WHERE id = :id', ['id' => self::EVENT]));
        self::assertSame(
            [['id' => $collectionId, 'competition_id' => null, 'series_id' => $seriesId->toString()]],
            $connection->fetchAllAssociative('SELECT id, competition_id, series_id FROM event_collection'),
        );
        self::assertSame(1, EventCollectionSeeding::entries($connection, $collectionId));
    }

    public function testASeriesListIsItsTeamsAndADraftTakesNobodyElsesPuzzles(): void
    {
        self::bootKernel();
        $connection = $this->connection();
        $home = EventCollectionHome::series(CompetitionSeriesFixture::SERIES_OFFLINE);
        $this->assertRefused(new SaveEventCollection(self::STRANGER, $home, true, EventCollectionAdders::Everybody, EventCollectionViewers::Everybody), EventCollectionNotFound::class);
        $this->dispatch(new SaveEventCollection(self::ADMIN, $home, true, EventCollectionAdders::Attendees, EventCollectionViewers::Everybody));
        $collectionId = $connection->fetchOne('SELECT id FROM event_collection WHERE series_id = :id', ['id' => CompetitionSeriesFixture::SERIES_OFFLINE]);
        self::assertIsString($collectionId);

        // Going to any of its dates
        self::assertSame(1, $this->dispatch(new AddPuzzlesToEventCollection(PlayerFixture::PLAYER_WITH_STRIPE, $collectionId, [PuzzleFixture::PUZZLE_500_01]))->changed);
        $this->assertRefused(new AddPuzzlesToEventCollection(self::STRANGER, $collectionId, [PuzzleFixture::PUZZLE_500_01]), EventCollectionNotOpen::class);

        $draft = EventCollectionSeeding::ofEvent($connection, OrganizationFixture::COMPETITION_DRAFT_NIGHT, 'everybody');
        $this->assertRefused(new AddPuzzlesToEventCollection(PlayerFixture::PLAYER_PRIVATE, $draft, [PuzzleFixture::PUZZLE_500_01]), EventCollectionNotFound::class);
        self::assertSame(1, $this->dispatch(new AddPuzzlesToEventCollection(self::ADMIN, $draft, [PuzzleFixture::PUZZLE_500_01]))->changed);
    }

    private function report(string $reporterId, string $entryId): ReportContent
    {
        return new ReportContent(
            reporterId: $reporterId,
            subjectType: ReportedContentType::EventPuzzle,
            subjectId: $entryId,
            reason: ContentReportReason::Other,
            details: null,
        );
    }

    /**
     * @phpstan-impure
     *
     * @return null|array{id: string, enabled: bool, who_can_add: string, who_can_see: string}
     */
    private function row(): null|array
    {
        /** @var false|array{id: string, enabled: bool, who_can_add: string, who_can_see: string} $row */
        $row = $this->connection()->fetchAssociative('SELECT id, enabled, who_can_add, who_can_see FROM event_collection WHERE competition_id = :id', ['id' => self::EVENT]);

        return $row === false ? null : $row;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }

    private function dispatch(object $message): SelectedPuzzlesOutcome
    {
        // Each write is a request of its own
        self::getContainer()->get(EventCollectionAccess::class)->reset();
        $result = self::getContainer()->get(MessageBusInterface::class)->dispatch($message)->last(HandledStamp::class)?->getResult();
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $result instanceof SelectedPuzzlesOutcome ? $result : new SelectedPuzzlesOutcome(0, 0, 0);
    }

    /**
     * @param class-string<Throwable> $expected
     */
    private function assertRefused(object $message, string $expected): void
    {
        try {
            $this->dispatch($message);
        } catch (Throwable $exception) {
            // A "not found" comes out of the bus as it is (UnwrapHttpExceptionMiddleware)
            self::assertInstanceOf($expected, $exception instanceof HandlerFailedException ? $exception->getPrevious() : $exception);
            self::getContainer()->get(EntityManagerInterface::class)->clear();

            return;
        }

        self::fail('Expected ' . $expected);
    }
}
