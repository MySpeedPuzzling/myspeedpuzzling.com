<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Message\AnswerTableKnock;
use SpeedPuzzling\Web\Message\BanFromLiveVideo;
use SpeedPuzzling\Web\Message\CallTablesBack;
use SpeedPuzzling\Web\Message\JoinOnlineTable;
use SpeedPuzzling\Web\Message\LeaveOnlineTable;
use SpeedPuzzling\Web\Message\OpenOnlineTable;
use SpeedPuzzling\Web\Message\PruneOnlineMessages;
use SpeedPuzzling\Web\Message\SendLoungeMessage;
use SpeedPuzzling\Web\Message\TakePersonOutOfVenue;
use SpeedPuzzling\Web\Message\TidyOnlineTables;
use SpeedPuzzling\Web\Message\VisitOnlineTable;
use SpeedPuzzling\Web\Query\GetLoungeMessages;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\JoinedOnlineTable;
use SpeedPuzzling\Web\Results\TidiedOnlineTables;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeTables;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\OnlineTableSeatStatus;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Tests\SharedAnswersOnTheirOwnCache;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Tables in the lounge (docs/features/online-competitions/venue-parts.md §4 "Tables", "As built: F3"): opening, sitting,
 * "Knock first", leaving, the caps (25 tables, 8 seats), closing (empty for 2 min, "Call tables back", 5 min before a
 * round), who may be at one (LoungeAccess - nobody solving, a seat from before their round no longer counts), the hosts'
 * visits (logged), a take out, the table's own chat, and the prune.
 *
 * The fixture's round is moved to "started half an hour ago" (TestClock: 2026-10-14 12:00 UTC), its clock not running
 * - the lounge is open and nobody is still solving.
 */
final class LoungeTablesTest extends KernelTestCase
{
    use SharedAnswersOnTheirOwnCache;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string NORA = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;
    private const string HOST = PlayerFixture::PLAYER_ADMIN;

    private MessageBusInterface $bus;
    private Connection $connection;
    private EntityManagerInterface $entityManager;
    private ClockInterface $clock;
    private string $scope;

    protected function setUp(): void
    {
        self::bootKernel();
        // Never the people or the board an earlier test of this worker left in the on-disk cache (SharedAnswersOnTheirOwnCache)
        self::giveSharedAnswersTheirOwnCache();
        $this->bus = self::getContainer()->get(MessageBusInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->clock = self::getContainer()->get(ClockInterface::class);

        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id",
            ['id' => self::ROUND],
        );
        // No other round of the event ahead today: nothing calls the tables back unless a test says so
        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-01 10:00:00' WHERE competition_id = :competition AND id <> :id",
            ['competition' => self::COMPETITION, 'id' => self::ROUND],
        );
        $this->entityManager->clear();

        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(self::ROUND);
        $this->scope = LiveVideoScope::hall($round)->value;
        $this->day(); // the fixture round makes a lounge day (fails otherwise)
    }

    public function testOpenSitKnockAnswerAndLeave(): void
    {
        $table = $this->open(self::OLIVIA, '  Coffee   &   <b>cake</b> ', knockFirst: true);

        $tables = $this->venueTables();
        self::assertCount(1, $tables);
        self::assertSame(1, $tables[0]['number']);
        self::assertSame('Coffee & <b>cake</b>', $tables[0]['name'], 'whitespace collapsed, the text kept as text (pages draw it by textContent)');
        self::assertTrue($tables[0]['knock']);
        self::assertSame([self::OLIVIA], $tables[0]['seats'], 'the opener sits at it');

        // A "Knock first" table: Arthur knocks, Olivia lets him in
        self::assertSame(OnlineTableSeatStatus::Knocking, $this->join(self::ARTHUR, $table)->status);
        self::assertSame([self::ARTHUR], $this->venueTables()[0]['knocks']);
        $this->assertRefused('not_at_table', fn () => $this->answer(self::NORA, $table, self::ARTHUR, true), 'only who sits there answers');
        self::assertTrue($this->answer(self::OLIVIA, $table, self::ARTHUR, true));
        self::assertEqualsCanonicalizing([self::OLIVIA, self::ARTHUR], $this->venueTables()[0]['seats']);
        self::assertSame([], $this->venueTables()[0]['knocks']);

        // Nora knocks and is not let in: her knock is gone, she may knock again
        $this->join(self::NORA, $table);
        self::assertFalse($this->answer(self::OLIVIA, $table, self::NORA, false));
        self::assertSame([], $this->venueTables()[0]['knocks']);
        $this->assertRefused('knock_gone', fn () => $this->answer(self::OLIVIA, $table, self::NORA, true));

        // A knock counts for a minute only
        $this->join(self::NORA, $table);
        $this->advance('+61 seconds');
        self::assertSame([], $this->venueTables()[0]['knocks'], 'a knock nobody answered runs out');

        // Opening another table leaves the first: one table per person
        $second = $this->open(self::ARTHUR, 'Tea');
        $tables = $this->venueTables();
        self::assertSame([2, [self::ARTHUR]], [$tables[1]['number'], $tables[1]['seats']]);
        self::assertSame([self::OLIVIA], $tables[0]['seats']);

        // Leaving: never refused, also when at no table
        $left = $this->dispatch(new LeaveOnlineTable(self::COMPETITION, $this->scope, self::OLIVIA));
        self::assertSame([$table], $left);
        self::assertSame([], $this->dispatch(new LeaveOnlineTable(self::COMPETITION, $this->scope, self::OLIVIA)));
        self::assertNotSame('', $second);
    }

    public function testTheNameAndTheCaps(): void
    {
        $this->assertRefused('empty', fn () => $this->open(self::OLIVIA, "  \n "));
        $this->assertRefused('too_long', fn () => $this->open(self::OLIVIA, str_repeat('é', 41)));
        $table = $this->open(self::OLIVIA, str_repeat('é', 40));

        // 8 seats: the 9th is refused
        $people = [self::OLIVIA];

        for ($i = 2; $i <= LoungeTables::MAX_SEATS; $i++) {
            $people[] = $person = $this->participant('Seat ' . $i);
            self::assertSame(OnlineTableSeatStatus::Sitting, $this->join($person, $table)->status);
        }

        $this->assertRefused('table_full', fn () => $this->join($this->participant('Ninth'), $table));
        self::assertCount(LoungeTables::MAX_SEATS, $this->venueTables()[0]['seats']);

        // 25 tables: the 26th is refused
        for ($i = 2; $i <= LoungeTables::MAX_TABLES; $i++) {
            $this->open($this->participant('Opener ' . $i), 'Table ' . $i);
        }

        $this->assertRefused('too_many_tables', fn () => $this->open($this->participant('Opener 26'), 'One more'));
        $venue = $this->venue();
        self::assertCount(LoungeTables::MAX_TABLES, $venue['tables']);
        self::assertFalse($venue['tablesOpenable']);
        self::assertCount(LoungeTables::MAX_SEATS, $people);
    }

    /**
     * A block made while somebody knocks (F3: at a table a block counts both ways, the two never sit together): letting
     * them in does not seat them - the knock goes, as if not let in ("Not this time" to the knocker, a knock that went to
     * whoever answered), never a "full" at a table that is not
     */
    public function testAKnockerBlockedSinceTheKnockIsNotLetIn(): void
    {
        $blocker = $this->participant('Blocker', PlayerFixture::PLAYER_WITH_FAVORITES);
        $knocker = $this->participant('Knocker', PlayerFixture::PLAYER_REGULAR);
        $table = $this->open(self::OLIVIA, 'Knock please', knockFirst: true);
        $this->join($blocker, $table);
        $this->answer(self::OLIVIA, $table, $blocker, true);
        self::assertSame(OnlineTableSeatStatus::Knocking, $this->join($knocker, $table)->status);

        $this->connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['blocker' => PlayerFixture::PLAYER_WITH_FAVORITES, 'blocked' => PlayerFixture::PLAYER_REGULAR],
        );

        self::assertFalse($this->answer(self::OLIVIA, $table, $knocker, true), 'not let in');
        $tables = $this->venueTables();
        self::assertSame([], $tables[0]['knocks'], 'the knock went');
        self::assertNotContains($knocker, $tables[0]['seats']);
    }

    /**
     * The venue hides a table from whoever is blocked either way by somebody knocking there, as by somebody sitting there:
     * joining or knocking there answers as at a closed table, the same as for a seat
     */
    public function testATableWithABlockedKnockerAnswersAsClosed(): void
    {
        $blocker = $this->participant('Blocker', PlayerFixture::PLAYER_WITH_FAVORITES);
        $other = $this->participant('Other', PlayerFixture::PLAYER_REGULAR);
        $table = $this->open(self::OLIVIA, 'Knock please', knockFirst: true);
        self::assertSame(OnlineTableSeatStatus::Knocking, $this->join($blocker, $table)->status);
        $this->connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (gen_uuid_v7(), :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['blocker' => PlayerFixture::PLAYER_WITH_FAVORITES, 'blocked' => PlayerFixture::PLAYER_REGULAR],
        );

        $this->assertRefused('table_gone', fn () => $this->join($other, $table));
    }

    /**
     * One person cannot hold the 25 tables by opening and leaving: a table its opener left within a minute, with nobody
     * else there, closes at once; an empty table waiting its 2 minutes holds none of the 25 (only tables somebody sits at
     * count). A host closes one table at once (logged) - it is gone for whoever wants to sit down.
     */
    public function testOpeningAndLeavingHoldsNoTablesAndAHostClosesOne(): void
    {
        $first = $this->open(self::OLIVIA, 'Gone at once');
        $this->dispatch(new LeaveOnlineTable(self::COMPETITION, $this->scope, self::OLIVIA));
        self::assertNotFalse($this->connection->fetchOne('SELECT closed_at FROM online_table WHERE id = :id AND closed_at IS NOT NULL', ['id' => $first]), 'closed at once');
        self::assertSame([], $this->venueTables());

        // Opening another one also leaves the first at once
        $second = $this->open(self::OLIVIA, 'Second');
        $third = $this->open(self::OLIVIA, 'Third');
        self::assertSame([$third], array_column($this->venueTables(), 'id'), 'the second closed as its opener moved on');

        // After a minute it is an ordinary empty table: open for 2 minutes, somebody may come - but it holds none of the 25
        $this->advance('+61 seconds');
        $this->dispatch(new LeaveOnlineTable(self::COMPETITION, $this->scope, self::OLIVIA));
        self::assertSame([[$third, []]], array_map(static fn (array $table): array => [$table['id'], $table['seats']], $this->venueTables()));

        for ($i = 1; $i <= LoungeTables::MAX_TABLES; $i++) {
            $this->open($this->participant('Opener ' . $i), 'Table ' . $i);
        }

        $venue = $this->venue();
        self::assertCount(LoungeTables::MAX_TABLES + 1, $venue['tables'], '25 tables somebody sits at, and the empty one');
        self::assertFalse($venue['tablesOpenable']);
        $this->assertRefused('too_many_tables', fn () => $this->open($this->participant('Opener 26'), 'One more'));
        self::assertNotSame($second, $third);

        // A host's Close: at once, logged; nobody sits down there any more
        $tables = $this->venueTables();
        $closing = $tables[1]['id'];
        self::assertTrue($this->dispatch(new \SpeedPuzzling\Web\Message\CloseOnlineTable(self::COMPETITION, $this->scope, $closing, self::HOST)));
        self::assertNotContains($closing, array_column($this->venueTables(), 'id'));
        self::assertContains('close_table', $this->logged());
        $this->assertRefused('table_gone', fn () => $this->join(self::ARTHUR, $closing));
        self::assertFalse($this->dispatch(new \SpeedPuzzling\Web\Message\CloseOnlineTable(self::COMPETITION, $this->scope, $closing, self::HOST)), 'closed already: nothing more');
    }

    /**
     * Nobody solving is at a table: a start (within its last minute) takes them away by the read rule, and after their
     * Done the seat from before does not count - only their own tap seats them again
     */
    public function testNobodySolvingIsAtATable(): void
    {
        $table = $this->open(self::NORA, 'Waiting room');
        self::assertSame(OnlineTableSeatStatus::Sitting, $this->join(self::OLIVIA, $table)->status);

        // Her round starts 5 s after she sat down
        $this->advance('+10 seconds');
        $this->setClock('running', '2026-10-14 12:00:05');
        self::assertSame([self::NORA], $this->venueTables()[0]['seats'], 'Olivia solves: not at the table');
        self::assertFalse($this->tables()->sitsAt($this->day(), $table, self::OLIVIA), 'nor gets its video key');
        $this->assertRefused('still_solving', fn () => $this->join(self::OLIVIA, $table));
        $this->assertRefused('still_solving', fn () => $this->open(self::OLIVIA, 'Mine'));
        $this->assertRefused('not_at_table', fn () => $this->say(self::OLIVIA, 'Hi', $table));

        // The round ran and stopped: her old seat does not come back by itself
        $this->setClock('stopped', '2026-10-14 12:00:05', stoppedAt: '2026-10-14 12:00:08');
        self::assertSame([self::NORA], $this->venueTables()[0]['seats'], 'a seat from before her round does not count');
        self::assertSame(OnlineTableSeatStatus::Sitting, $this->join(self::OLIVIA, $table)->status, 'her own tap seats her again');
        self::assertEqualsCanonicalizing([self::NORA, self::OLIVIA], $this->venueTables()[0]['seats']);
    }

    /**
     * The read rule takes a solver off the table at once; the answer then says there is something to tidy, and the tidy
     * names them for the table's video room (LoungeRemoval) - an old key is no silent way back
     */
    public function testAStartGivesTheTidyTheSolverToTakeOutOfTheTablesRoom(): void
    {
        $table = $this->open(self::NORA, 'Waiting room');
        $this->join(self::OLIVIA, $table);
        $this->venueService()->forget($this->scope);
        self::assertNull($this->venueService()->tableTidyOf($this->day()), 'nothing to tidy');

        $this->advance('+10 seconds');
        $this->setClock('running', '2026-10-14 12:00:05');
        self::assertNotNull($this->venueService()->tableTidyOf($this->day()));

        $tidied = $this->dispatch(new TidyOnlineTables(self::COMPETITION, $this->scope));
        self::assertInstanceOf(TidiedOnlineTables::class, $tidied);
        self::assertSame([$table => [self::OLIVIA]], $tidied->leaving);
        self::assertSame([], $tidied->closed);
        $this->venueService()->forget($this->scope);
        self::assertNull($this->venueService()->tableTidyOf($this->day()), 'tidied');
    }

    public function testATableClosesTwoMinutesAfterItEmptiedAndTheTidyClosesIt(): void
    {
        $table = $this->open(self::OLIVIA, 'Short one');
        // Sat there over a minute (left sooner, it would close at once - testOpeningAndLeavingHoldsNoTablesAndAHostClosesOne)
        $this->advance('+61 seconds');
        $this->dispatch(new LeaveOnlineTable(self::COMPETITION, $this->scope, self::OLIVIA));

        $this->advance('+119 seconds');
        self::assertCount(1, $this->venueTables(), 'still open: somebody may come');
        $this->advance('+2 seconds');
        self::assertSame([], $this->venueTables());

        $tidied = $this->dispatch(new TidyOnlineTables(self::COMPETITION, $this->scope));
        self::assertInstanceOf(TidiedOnlineTables::class, $tidied);
        self::assertSame([$table], $tidied->closed);
        self::assertNotFalse($this->connection->fetchOne('SELECT closed_at FROM online_table WHERE id = :id', ['id' => $table]));
        $this->assertRefused('table_gone', fn () => $this->join(self::ARTHUR, $table));
    }

    /**
     * The lazy tidy claims what is due before the work (150 pages reading the same answer tidy once) and gives it back
     * when the work fails - a failed tidy is never remembered as done, the next read tries again
     */
    public function testAFailedTidyIsNotRememberedAsDone(): void
    {
        $this->open(self::OLIVIA, 'Due soon');
        $this->advance('+61 seconds');
        $this->dispatch(new LeaveOnlineTable(self::COMPETITION, $this->scope, self::OLIVIA));
        $this->advance('+121 seconds');
        $this->entityManager->clear();
        $venue = $this->venueService();
        $venue->forget($this->scope);
        $fingerprint = $venue->tableTidyOf($this->day());
        self::assertNotNull($fingerprint, 'the closed table is due - no test otherwise');
        $told = self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeLapsesTold::class);
        $failing = new class () implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): \Symfony\Component\Messenger\Envelope
            {
                throw new \RuntimeException('The database is away');
            }
        };
        $tidy = new \SpeedPuzzling\Web\Services\Lounge\LoungeTablesTidy(
            $venue,
            $told,
            $failing,
            self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeRemoval::class),
            self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeSignal::class),
            new \Psr\Log\NullLogger(),
        );

        $tidy->tidyIfDue($this->day());

        self::assertSame(['tables.' . $fingerprint], $told->untold($this->scope, ['tables.' . $fingerprint]), 'the next read tries again');
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM online_table WHERE closed_at IS NOT NULL'), 'nothing was tidied');
    }

    public function testCallTablesBackAndARoundCallsThemBackFiveMinutesBefore(): void
    {
        $this->open(self::OLIVIA, 'One');
        $this->open(self::ARTHUR, 'Two');

        self::assertSame(2, $this->dispatch(new CallTablesBack(self::COMPETITION, $this->scope, self::HOST)));
        $tables = $this->venueTables();
        self::assertSame([TestClock::now()->getTimestamp() * 1000 + 30_000, TestClock::now()->getTimestamp() * 1000], [$tables[0]['closesAtMs'], $tables[0]['countdownFromMs']], 'a 30-second countdown');
        $this->advance('+31 seconds');
        self::assertSame([], $this->venueTables());
        self::assertContains('call_tables_back', $this->logged());

        // A round planned at 12:10: from 12:04 no new table (it would close at once), at 12:05 every table closes
        $round = $this->entityManager->find(CompetitionRound::class, self::ROUND) ?? self::fail('no round');
        $next = new CompetitionRound(id: Uuid::uuid7(), competition: $round->competition, name: 'Next', minutesLimit: 60, startsAt: new \DateTimeImmutable('2026-10-14 12:10:00 UTC'));
        $this->entityManager->persist($next);
        $this->entityManager->persist(new OnlineRound(Uuid::uuid7(), $next, TestClock::now()->modify('-7 days'), null));
        $this->entityManager->flush();
        $this->entityManager->clear();
        $table = $this->open(self::NORA, 'Before the round');
        self::assertSame(strtotime('2026-10-14 12:05:00 UTC') * 1000, $this->venueTables()[0]['closesAtMs']);
        $this->advance('+4 minutes');
        $this->assertRefused('round_soon', fn () => $this->open(self::OLIVIA, 'Too late'));
        self::assertFalse($this->venue()['tablesOpenable']);
        $this->advance('+1 minute');
        self::assertSame([], $this->venueTables());
        $this->assertRefused('table_gone', fn () => $this->join(self::OLIVIA, $table));
    }

    /**
     * A host's visit is written and logged, the table's pages are told ("A moderator is here"); a take out deletes every seat
     */
    public function testAHostsVisitIsAnnouncedAndATakeOutEmptiesTheirSeats(): void
    {
        $table = $this->open(self::OLIVIA, 'Visited');
        $this->dispatch(new VisitOnlineTable(self::COMPETITION, $this->scope, $table, self::HOST));
        self::assertSame(1, $this->venueTables()[0]['hosts']);
        self::assertTrue($this->tables()->isVisitedBy($this->day(), $table, self::HOST));
        $own = $this->venueService()->tableOf($this->day(), self::OLIVIA, [], null, null);
        self::assertNotNull($own);
        self::assertTrue($own['moderator'], 'her page says "A moderator is here"');
        self::assertContains(LiveVideoVoices::EVERY_HOST, $own['voices'], 'every host is heard there, never silently');

        $this->dispatch(new VisitOnlineTable(self::COMPETITION, $this->scope, $table, self::HOST, visit: false));
        self::assertSame(0, $this->venueTables()[0]['hosts']);
        self::assertSame(['visit_table', 'leave_table'], $this->logged());

        $this->dispatch(new TakePersonOutOfVenue(self::COMPETITION, $this->scope, self::OLIVIA, false, self::HOST, Uuid::uuid7()->toString()));
        self::assertSame(0, $this->rows('online_table_seat'));
    }

    /**
     * The control room's live-video ban (BanFromLiveVideo) takes the seats too, as a take-out: no ghost seat left listed -
     * with the video id among the table's voices - until the banned page stops beating
     */
    public function testALiveVideoBanEmptiesTheirSeats(): void
    {
        $table = $this->open(self::OLIVIA, 'Banned');
        self::assertSame(1, $this->rows('online_table_seat'));

        $calls = count(\SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock::requests());
        $this->dispatch(new BanFromLiveVideo(Uuid::uuid7()->toString(), self::COMPETITION, self::OLIVIA, self::HOST, null));

        self::assertSame(0, $this->rows('online_table_seat'));
        self::assertCount($calls, \SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock::requests(), 'no video call inside the ban (its controller takes them out of the rooms afterwards)');
        // Through LeaveOnlineTable (the lounge's lock - seats are written under it only): a table its opener leaves within
        // a minute, nobody else there, closes at once - a bare seat delete would leave it open and empty
        self::assertNotNull($this->connection->fetchOne('SELECT closed_at FROM online_table WHERE id = :id', ['id' => $table]), 'the ban took the seat without the leave');
        // The ban's controller signals the venue (LoungeSignal::venueChanged()): the shared answer is built again
        $this->entityManager->clear();
        $this->venueService()->forget($this->scope);
        self::assertNull($this->venueService()->tableOf($this->day(), self::OLIVIA, [], null, null), 'not at the table any more');
        self::assertSame([], array_values(array_filter($this->venueTables(), static fn (array $ref): bool => $ref['id'] === $table && $ref['seats'] !== [])));
    }

    public function testATablesChatIsOnlyForWhoSitsThere(): void
    {
        $table = $this->open(self::OLIVIA, 'Chatty');
        $this->join(self::ARTHUR, $table);

        self::assertTrue($this->say(self::OLIVIA, 'Just us', $table));
        $this->assertRefused('not_at_table', fn () => $this->say(self::NORA, 'Me too?', $table));

        $messages = self::getContainer()->get(GetLoungeMessages::class);
        self::assertSame(['Just us'], array_column($messages->forViewer(LiveVideoScope::table($table)->value, [], null)['messages'], 'text'));
        self::assertSame([], $messages->forViewer($this->scope, [], null)['messages'], 'not in the hall\'s chat');

        // A host visiting writes there too
        $this->dispatch(new VisitOnlineTable(self::COMPETITION, $this->scope, $table, self::HOST));
        self::assertTrue($this->dispatch(new SendLoungeMessage(Uuid::uuid7()->toString(), self::COMPETITION, $this->scope, self::ROUND, null, self::HOST, 'Hello table', $table)));
    }

    /**
     * Whom the viewer blocked is not listed at any table, nor heard or seen at theirs
     */
    public function testBlockedPeopleAreNotListedAtTables(): void
    {
        $blocked = $this->participant('Blocked Person', PlayerFixture::PLAYER_WITH_FAVORITES);
        $table = $this->open(self::OLIVIA, 'Mixed');
        $this->join($blocked, $table);
        $this->join(self::ARTHUR, $table);

        $day = $this->day();
        $this->venueService()->forget($this->scope);
        // Sitting there themselves (a block made while both sat): the table is theirs, the blocked one is left out
        $venue = $this->venueService()->forViewer($day, [PlayerFixture::PLAYER_WITH_FAVORITES], self::OLIVIA, null);
        self::assertEqualsCanonicalizing([self::OLIVIA, self::ARTHUR], $venue['tables'][0]['seats']);
        $own = $this->venueService()->tableOf($day, self::OLIVIA, [PlayerFixture::PLAYER_WITH_FAVORITES], null, null);
        self::assertNotNull($own);
        self::assertArrayNotHasKey($blocked, $own['seats']);
        self::assertArrayHasKey(self::ARTHUR, $own['seats']);
        // Not at it: a table where somebody blocked either way sits is not listed at all (a join is refused as full)
        self::assertSame([], $this->venueService()->forViewer($day, [PlayerFixture::PLAYER_WITH_FAVORITES], self::NORA, null)['tables']);

        // A table the blocked person opened and left: its name (their text) is not shown to the blocker - "Table 2" only
        $theirs = $this->open($blocked, 'Their words');
        // `people` can name whoever sits at a table, also somebody entered in none of the day's rounds
        self::assertContains($blocked, self::getContainer()->get(GetLoungeMessages::class)->writersOf($this->scope));
        $this->join(self::NORA, $theirs);
        $this->dispatch(new LeaveOnlineTable(self::COMPETITION, $this->scope, $blocked));
        $this->venueService()->forget($this->scope);
        $this->entityManager->clear();
        $venue = $this->venueService()->forViewer($day, [PlayerFixture::PLAYER_WITH_FAVORITES], self::OLIVIA, null);
        self::assertSame([$theirs, null, [self::NORA]], [$venue['tables'][1]['id'], $venue['tables'][1]['name'], $venue['tables'][1]['seats']]);
        self::assertSame('Their words', $this->venueService()->forViewer($day, [], null, null)['tables'][1]['name'], 'anybody else reads it');
    }

    /**
     * Two phones at the same moment (the 25th table, the 8th seat): the caps are counted under the lounge's lock, and that
     * lock is held until the new row is committed - a second writer that took it before the commit would count the old rows
     * and both would get in (CreateAffiliatePayoutConcurrencyTest's way of proving it without two processes)
     */
    public function testTheCapsAreCountedUnderTheLoungesLockUntilTheCommit(): void
    {
        $container = self::getContainer();
        $lockFactory = $container->get(\Symfony\Component\Lock\LockFactory::class);
        $entityManager = $container->get(EntityManagerInterface::class);
        $listener = new class ($lockFactory, \SpeedPuzzling\Web\Value\LoungeLock::key($this->scope)) {
            /** @var list<bool> */
            public array $freeDuringFlush = [];

            public function __construct(
                private readonly \Symfony\Component\Lock\LockFactory $lockFactory,
                private readonly string $key,
            ) {
            }

            public function postFlush(): void
            {
                $concurrent = $this->lockFactory->createLock($this->key);
                $free = $concurrent->acquire(blocking: false);
                $this->freeDuringFlush[] = $free;

                if ($free) {
                    $concurrent->release();
                }
            }
        };
        $entityManager->getEventManager()->addEventListener(\Doctrine\ORM\Events::postFlush, $listener);

        try {
            $table = $this->open(self::OLIVIA, 'Race');
            $this->join(self::ARTHUR, $table);
        } finally {
            $entityManager->getEventManager()->removeEventListener(\Doctrine\ORM\Events::postFlush, $listener);
        }

        self::assertNotSame([], $listener->freeDuringFlush, 'nothing was written - no test');
        self::assertNotContains(true, $listener->freeDuringFlush, 'another phone could count the tables or seats before this one\'s row was committed');
        $after = $lockFactory->createLock(\SpeedPuzzling\Web\Value\LoungeLock::key($this->scope));
        self::assertTrue($after->acquire(blocking: false), 'the lock is let go after the commit');
        $after->release();
    }

    public function testTablesArePrunedWithTheChat(): void
    {
        $this->open(self::OLIVIA, 'Old');
        $this->advance('+31 days');
        $this->dispatch(new PruneOnlineMessages());
        self::assertSame(0, $this->rows('online_table'));
        self::assertSame(0, $this->rows('online_table_seat'));
    }

    private function open(string $participantId, string $name, bool $knockFirst = false): string
    {
        $tableId = Uuid::uuid7()->toString();
        $this->dispatch(new OpenOnlineTable($tableId, self::COMPETITION, $this->scope, self::ROUND, $participantId, $name, $knockFirst));

        return $tableId;
    }

    private function join(string $participantId, string $tableId): JoinedOnlineTable
    {
        $joined = $this->dispatch(new JoinOnlineTable(self::COMPETITION, $this->scope, self::ROUND, $participantId, $tableId));
        self::assertInstanceOf(JoinedOnlineTable::class, $joined);

        return $joined;
    }

    private function answer(string $participantId, string $tableId, string $knockerId, bool $letIn): bool
    {
        $answer = $this->dispatch(new AnswerTableKnock(self::COMPETITION, $this->scope, self::ROUND, $participantId, $tableId, $knockerId, $letIn));
        self::assertIsBool($answer);

        return $answer;
    }

    private function say(string $participantId, string $text, string $tableId): bool
    {
        $result = $this->dispatch(new SendLoungeMessage(Uuid::uuid7()->toString(), self::COMPETITION, $this->scope, self::ROUND, $participantId, null, $text, $tableId));
        self::assertIsBool($result);

        return $result;
    }

    /**
     * @return array{tables: list<array<string, mixed>>, tablesOpenable: bool, ...}
     */
    private function venue(): array
    {
        $day = $this->day();
        $this->venueService()->forget($this->scope);

        return $this->venueService()->forViewer($day, [], null, null);
    }

    /**
     * @phpstan-impure read anew each time
     * @return list<array{id: string, number: int, name: string, knock: bool, seats: list<string>, knocks: list<string>, hosts: int, closesAtMs: int, countdownFromMs: null|int}>
     */
    private function venueTables(): array
    {
        $this->entityManager->clear();
        /** @var list<array{id: string, number: int, name: string, knock: bool, seats: list<string>, knocks: list<string>, hosts: int, closesAtMs: int, countdownFromMs: null|int}> $tables */
        $tables = $this->venue()['tables'];

        return $tables;
    }

    private function day(): LoungeDay
    {
        return self::getContainer()->get(LoungeDays::class)->ofScope(self::COMPETITION, $this->scope) ?? self::fail('no lounge day');
    }

    private function tables(): LoungeTables
    {
        return self::getContainer()->get(LoungeTables::class);
    }

    private function venueService(): LoungeVenue
    {
        return self::getContainer()->get(LoungeVenue::class);
    }

    private function setClock(string $status, string $startedAt, null|string $stoppedAt = null): void
    {
        $this->connection->executeStatement(
            'UPDATE competition_round SET stopwatch_status = :status, stopwatch_started_at = :at, stopwatch_stopped_at = :stopped WHERE id = :id',
            ['id' => self::ROUND, 'status' => $status, 'at' => $startedAt, 'stopped' => $stoppedAt],
        );
        $this->entityManager->clear();
        $this->venueService()->forget($this->scope);
    }

    private function advance(string $modifier): void
    {
        self::assertInstanceOf(MockClock::class, $this->clock);
        $this->clock->modify($modifier);
    }

    private function dispatch(object $message): mixed
    {
        $envelope = $this->bus->dispatch($message);
        $this->entityManager->clear();

        return $envelope->last(HandledStamp::class)?->getResult();
    }

    private function assertRefused(string $reason, callable $action, string $why = ''): void
    {
        try {
            $action();
            self::fail('Expected the refusal ' . $reason . ($why === '' ? '' : ' - ' . $why));
        } catch (HandlerFailedException $exception) {
            $refusal = $exception->getPrevious();
            self::assertInstanceOf(LoungeRefused::class, $refusal);
            self::assertSame($reason, $refusal->reason, $why);
        } finally {
            $this->entityManager->clear();
        }
    }

    private function rows(string $table): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM ' . $table);

        return is_numeric($count) ? (int) $count : -1;
    }

    /**
     * @return list<string>
     */
    private function logged(): array
    {
        /** @var list<string> $actions */
        $actions = $this->connection->fetchFirstColumn('SELECT action FROM online_moderation_action ORDER BY happened_at, id');

        return $actions;
    }

    private function participant(string $name, null|string $playerId = null): string
    {
        $participant = new CompetitionParticipant(
            id: Uuid::uuid7(),
            name: $name,
            country: 'cz',
            competition: $this->entityManager->find(Competition::class, self::COMPETITION) ?? self::fail('no competition'),
            source: ParticipantSource::Imported,
        );

        if ($playerId !== null) {
            $participant->connect($this->entityManager->find(Player::class, $playerId) ?? self::fail('no player'), TestClock::now());
        }

        $this->entityManager->persist($participant);
        $this->entityManager->flush();
        $this->entityManager->clear();

        return $participant->id->toString();
    }
}
