<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Message\AdvanceQualified;
use SpeedPuzzling\Web\Message\ApplyParticipantImport;
use SpeedPuzzling\Web\Message\JoinCompetition;
use SpeedPuzzling\Web\Message\LeaveCompetition;
use SpeedPuzzling\Web\Message\MarkParticipantPaid;
use SpeedPuzzling\Web\Message\PromoteParticipantFromWaitlist;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\Message\TakeEntryOutOfRound;
use SpeedPuzzling\Web\Results\AdvancementPlan;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Services\ParticipantImport\ParticipantImportPlanner;
use SpeedPuzzling\Web\Services\RoundResultChangesParser;
use SpeedPuzzling\Web\Tests\ConcurrentRequestsCache;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\MessageHandler\ParticipantsSheet\SheetChangeSets;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\AdvanceDistribution;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\OnlineAccessLightContext;
use SpeedPuzzling\Web\Value\ParticipantImportMode;
use SpeedPuzzling\Web\Value\ParticipantImportRowData;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\ParticipantImportRows;
use SpeedPuzzling\Web\Value\RoundResultField;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Somebody comes into a round that runs, whichever way (SignalOnlineEventPeopleChanged): solving now, so their camera in the
 * lounge is out - and the open pages are told to read the lounge, once, after the commit. Without the signal they kept
 * showing it until their own read half a minute later. The join link and the venue door: JoinOnlineRoundHandlerTest,
 * OnlineVenueCheckInTest.
 */
final class OnlineRoundEntrantsSignalTest extends KernelTestCase
{
    use SheetChangeSets;

    private const string EVENT = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string NORA = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;
    private const string ORGANISER = PlayerFixture::PLAYER_ADMIN;
    private const string ANOTHER_PLAYER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string ANOTHER_ROUND = '018d0050-0000-0000-0000-0000000e0001';

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        // The shared answers of this test only - and kept between two of its requests
        self::getContainer()->set('cache.app', new ConcurrentRequestsCache());
        $this->database = self::getContainer()->get(Connection::class);
        // Runs since two minutes ago; a round without online timing beside it
        $this->database->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:58:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:58:00', stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => self::ROUND],
        );
        $round = self::getContainer()->get(EntityManagerInterface::class)->find(CompetitionRound::class, self::ROUND);
        self::assertNotNull($round);
        self::getContainer()->get(EntityManagerInterface::class)->persist(new CompetitionRound(
            id: Uuid::fromString(self::ANOTHER_ROUND),
            competition: $round->competition,
            name: 'Morning round',
            minutesLimit: 60,
            startsAt: $round->startsAt->modify('-3 hours'),
            category: $round->category,
        ));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->database->executeStatement(
            "INSERT INTO online_lounge_camera (id, competition_id, scope, participant_id, custom_participant_id, shown_at, presence_round_id, presence_key)
             VALUES (gen_uuid_v7(), :competition, :scope, :participant, 'p:nora', '2026-10-14 11:59:00', :round, 'noras-phone')",
            ['competition' => self::EVENT, 'scope' => LiveVideoScope::hall($round)->value, 'participant' => self::NORA, 'round' => self::ROUND],
        );
        self::getContainer()->get(OnlinePresence::class)->seen(self::EVENT, self::NORA, 'noras-phone', TestClock::milliseconds());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function waysIn(): iterable
    {
        yield 'added in the participants sheet' => ['sheet'];
        yield 'moved from another round' => ['move'];
        yield 'the import' => ['import'];
        yield 'a new entry at the results desk' => ['desk'];
        yield 'advanced from another round' => ['advance'];
        yield 'a spot for somebody on the waitlist' => ['promote'];
        yield 'on the waitlist, paid' => ['paid'];
        yield 'going again, with the places of before' => ['again'];
    }

    #[DataProvider('waysIn')]
    public function testWhoComesIntoARunningRoundIsOutOfTheLoungeAndThePagesAreToldOnce(string $way): void
    {
        $this->prepare($way);
        self::assertSame([self::NORA], $this->cameras());
        $this->hub()->reset();

        $this->comeIn($way);

        self::assertSame([['type' => 'online.venue', 'roundId' => self::ROUND]], $this->signals('online.venue'));
        self::assertCount(1, $this->signals('online.people'));
        self::assertSame([], $this->cameras());
        self::assertTrue($this->isEntered());
    }

    /**
     * Their own phone: the next beat names the round that runs, not the lookup kept for a minute - once, then it is kept again
     */
    #[DataProvider('waysIn')]
    public function testTheirOwnPageHearsOfTheRoundWithItsNextBeat(string $way): void
    {
        $token = OnlineToken::generate();
        $this->database->executeStatement('UPDATE competition_participant SET online_token = :token WHERE id = :id', ['token' => $token, 'id' => self::NORA]);
        $this->prepare($way);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        if (in_array($way, ['promote', 'paid', 'again'], true)) {
            // Not going yet: there was no page
            $this->comeIn($way);
            self::assertNotNull($this->beat($token)->entryId);

            return;
        }

        self::assertNull($this->beat($token)->entryId);
        $this->comeIn($way);

        // With 150 open pages each looks its link up once more, with its own next beat - so this stays a handful
        $statements = self::getContainer()->get('doctrine.debug_data_holder');
        $statements->reset();
        self::assertNotNull($this->beat($token)->entryId);
        self::assertLessThanOrEqual(4, count($statements->getData()['default'] ?? []));

        $statements->reset();
        self::assertNotNull($this->beat($token)->entryId);
        self::assertSame([], $statements->getData()['default'] ?? []);
    }

    /**
     * Two people in one save: one signal - and the people are forgotten before any page is told
     */
    public function testASaveOfManyRowsTellsTheLoungeOnce(): void
    {
        $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);

        $this->applySheetChanges([
            self::sheetGroup(self::placeChange(self::NORA, self::ROUND, 'out', 'in')),
            self::sheetGroup(self::placeChange(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, self::ROUND, 'out', 'in')),
        ], competitionId: self::EVENT);

        self::assertSame(['online.board', 'online.people', 'online.venue'], $this->signalled());
    }

    /**
     * Nothing written, nobody told: a dry run, and a plan nobody is on
     */
    public function testADryRunTellsNobody(): void
    {
        $this->applySheetChanges([self::sheetGroup(self::placeChange(self::NORA, self::ROUND, 'out', 'in'))], dryRun: true, competitionId: self::EVENT);
        $this->prepare('advance');
        $this->plan();

        self::assertSame([], $this->signalled());
    }

    public function testOutOfARoundIsToldToo(): void
    {
        $entry = $this->enter(self::ROUND);
        self::assertSame([], $this->cameras());

        $this->dispatch(new TakeEntryOutOfRound(self::EVENT, self::ROUND, 'participant_round:' . $entry));

        self::assertSame(['online.people', 'online.venue'], $this->signalled());
        self::assertSame([self::NORA], $this->cameras());
    }

    public function testWhoLeavesTheEventIsToldToo(): void
    {
        $this->enter(self::ROUND);
        $this->database->executeStatement("UPDATE competition_participant SET player_id = :player, source = 'self_joined' WHERE id = :id", ['player' => self::ANOTHER_PLAYER, 'id' => self::NORA]);

        $this->dispatch(new LeaveCompetition(self::EVENT, self::ANOTHER_PLAYER));

        self::assertSame(['online.board', 'online.people', 'online.venue'], $this->signalled());
    }

    /**
     * An event days away has no open page: one statement, nobody is told
     */
    public function testAnEventOfAnotherWeekTellsNobody(): void
    {
        $this->database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-20 12:00:00', stopwatch_status = NULL, stopwatch_started_at = NULL WHERE id = :id", ['id' => self::ROUND]);

        $this->applySheetChanges([self::sheetGroup(self::placeChange(self::NORA, self::ROUND, 'out', 'in'))], competitionId: self::EVENT);

        self::assertSame([[], []], [$this->signals('online.people'), $this->signals('online.venue')]);
    }

    /**
     * A new way into a round or a pair: it has to send the signal - a lounge camera goes off by it (above), also for good
     * when the pair has a solve recorded in advance (AdvanceCameraOff)
     */
    public function testWhateverPutsSomebodyIntoARoundOrALineUpSendsTheSignal(): void
    {
        $found = [];

        foreach (new Finder()->files()->in(__DIR__ . '/../../src')->name('*.php')->contains('/new CompetitionParticipantRound\\(|->assignToTeam\\(|(?:ParticipantImportApplier|OnlineTeamSetUp|ApprovalUndo) \\$|\\$this->roundRegistrations->(?:apply|enter)\\(/') as $file) {
            $name = $file->getFilenameWithoutExtension();

            // These write for whoever uses them (on the list by their name; TeamRegistrations by RoundRegistrations alone)
            if (in_array($name, ['ParticipantImportApplier', 'OnlineTeamSetUp', 'RoundRegistrations', 'TeamRegistrations', 'ApprovalUndo'], true)) {
                continue;
            }

            // One handler calls the importer, and sends the signal for it
            $sender = $name === 'CompetitionParticipantImporter' ? __DIR__ . '/../../src/MessageHandler/ImportCompetitionParticipantsHandler.php' : $file->getPathname();
            $found[] = $name;
            self::assertStringContainsString('new SignalOnlineEventPeopleChanged(', (string) file_get_contents($sender), $name . ' puts people into a round without SignalOnlineEventPeopleChanged.');
        }

        self::assertContains('JoinOnlineRoundHandler', $found);
        self::assertContains('VenueTeamWriter', $found);
        self::assertGreaterThanOrEqual(6, count($found));
    }

    private function prepare(string $way): void
    {
        match ($way) {
            'move' => $this->enter(self::ANOTHER_ROUND),
            'advance' => $this->database->executeStatement(
                "UPDATE competition_participant_round SET result_seconds = 1800, qualified_at = '2026-10-14 10:00:00' WHERE id = :id",
                ['id' => $this->enter(self::ANOTHER_ROUND)],
            ),
            'promote', 'paid' => $this->onTheWaitlist(),
            'again' => $this->leftBefore(),
            default => null,
        };
    }

    private function comeIn(string $way): void
    {
        match ($way) {
            'sheet' => $this->applySheetChanges([self::sheetGroup(self::placeChange(self::NORA, self::ROUND, 'out', 'in'))], competitionId: self::EVENT),
            'move' => $this->applySheetChanges([self::sheetGroup(
                self::placeChange(self::NORA, self::ANOTHER_ROUND, 'in', 'out'),
                self::placeChange(self::NORA, self::ROUND, 'out', 'in'),
            )], competitionId: self::EVENT),
            'import' => $this->import(),
            'desk' => $this->dispatch(new RecordRoundResults(self::EVENT, self::ROUND, self::ORGANISER, RoundResultChangesParser::parse([[
                'clientChangeId' => Uuid::uuid7()->toString(),
                'newEntry' => ['clientEntryId' => Uuid::uuid7()->toString(), 'kind' => 'person', 'participantId' => self::NORA],
                'field' => RoundResultField::TableNumber->value,
                'from' => null,
                'to' => 12,
            ]]))),
            'advance' => $this->dispatch(new AdvanceQualified(
                self::EVENT,
                [self::ANOTHER_ROUND],
                [self::ROUND],
                AdvanceDistribution::Single,
                dryRun: false,
                planHash: $this->plan()->planHash,
            )),
            'promote' => $this->dispatch(new PromoteParticipantFromWaitlist(self::EVENT, self::NORA)),
            'paid' => $this->dispatch(new MarkParticipantPaid(self::EVENT, self::NORA, promoteFromWaitlist: true)),
            'again' => $this->dispatch(new JoinCompetition(self::EVENT, self::ANOTHER_PLAYER)),
            default => self::fail($way),
        };
    }

    private function plan(): AdvancementPlan
    {
        $plan = $this->dispatch(new AdvanceQualified(self::EVENT, [self::ANOTHER_ROUND], [self::ROUND], AdvanceDistribution::Single));
        self::assertInstanceOf(AdvancementPlan::class, $plan);
        self::assertCount(1, $plan->assignments);

        return $plan;
    }

    private function import(): void
    {
        $rows = new ParticipantImportRows([new ParticipantImportRowData(rowNumber: 2, name: 'Nora Notoken', participantId: self::NORA, roundNames: 'Online Round')], roundsMapped: true);
        $plan = self::getContainer()->get(ParticipantImportPlanner::class)->plan(self::EVENT, $rows, ParticipantImportMode::Update);
        $this->dispatch(new ApplyParticipantImport(self::EVENT, $rows, ParticipantImportMode::Update->value, $plan->fingerprint));
    }

    private function onTheWaitlist(): void
    {
        $this->enter(self::ROUND);
        $this->database->executeStatement('UPDATE competition SET registration_managed = true WHERE id = :id', ['id' => self::EVENT]);
        $this->database->executeStatement("UPDATE competition_participant SET registration_status = 'waitlisted' WHERE id = :id", ['id' => self::NORA]);
    }

    private function leftBefore(): void
    {
        $this->enter(self::ROUND);
        $this->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::EVENT]);
        $this->database->executeStatement(
            "UPDATE competition_participant SET player_id = :player, source = 'self_joined', deleted_at = '2026-10-13 12:00:00' WHERE id = :id",
            ['player' => self::ANOTHER_PLAYER, 'id' => self::NORA],
        );
    }

    private function enter(string $roundId): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (:id, :participant, :round)', ['id' => $id, 'participant' => self::NORA, 'round' => $roundId]);

        return $id;
    }

    private function isEntered(): bool
    {
        return $this->database->fetchOne('SELECT COUNT(*) FROM competition_participant_round WHERE participant_id = :id AND round_id = :round', ['id' => self::NORA, 'round' => self::ROUND]) === 1;
    }

    /**
     * What a page gets that reads the lounge now - the shared answer of a moment ago included
     *
     * @return list<string>
     */
    private function cameras(): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $round = self::getContainer()->get(EntityManagerInterface::class)->find(CompetitionRound::class, self::ROUND);
        self::assertNotNull($round);
        $day = self::getContainer()->get(LoungeDays::class)->ofRound($round);
        self::assertNotNull($day);

        return array_column(self::getContainer()->get(LoungeVenue::class)->of($day)['cameras'], 'id');
    }

    private function beat(string $token): OnlineAccessLightContext
    {
        return self::getContainer()->get(OnlineAccessLight::class)->forToken($token);
    }

    private function dispatch(object $message): mixed
    {
        return self::getContainer()->get(MessageBusInterface::class)->dispatch($message)->last(HandledStamp::class)?->getResult();
    }

    private function hub(): NullMercureHub
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);

        return $hub;
    }

    /**
     * @return list<array<mixed>>
     */
    private function signals(string $type): array
    {
        $signals = [];

        foreach ($this->hub()->getPublishedUpdates() as $update) {
            $data = json_decode($update->getData(), true);

            if (is_array($data) && ($data['type'] ?? null) === $type) {
                $signals[] = $data;
            }
        }

        return $signals;
    }

    /**
     * @return list<string> the online signals in their order
     */
    private function signalled(): array
    {
        $types = [];

        foreach ($this->hub()->getPublishedUpdates() as $update) {
            $data = json_decode($update->getData(), true);
            $type = is_array($data) ? $data['type'] ?? null : null;

            if (is_string($type) && str_starts_with($type, 'online.')) {
                $types[] = $type;
            }
        }

        return $types;
    }
}
