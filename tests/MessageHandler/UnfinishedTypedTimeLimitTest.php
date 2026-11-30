<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultNeedsTimeLimit;
use SpeedPuzzling\Web\Exceptions\UnfinishedResultNeedsTypedTimeLimit;
use SpeedPuzzling\Web\Exceptions\UnfinishedTotalTimeWithinLimit;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AddUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Message\EditUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\SetCompetitionRoundPuzzles;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\RoundResults\RoundResultsReconciler;
use SpeedPuzzling\Web\Services\UnfinishedResults\RoundTimeLimitFromResult;
use SpeedPuzzling\Web\Query\CountRoundFinishedTimesOverLimit;
use SpeedPuzzling\Web\Entity\Player;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\ImportedEventSeeding;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundTimezone;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * "Typed time limit" (docs/features/competitions-management/unfinished-results-plan.md, Jan 2026-11-30): an unfinished
 * result at an event whose round has no time limit yet - or that has no round for the puzzle and solo/pair/team - is
 * recorded with the limit the player types. The limit is the same for everyone in the round, so it becomes the round's
 * (once, never over a limit it has; recorded who typed it; the organiser's save makes it theirs), unless it would put
 * most of the round's finished times over it (a typo - kept on that result only, a warning asks a person to look).
 *
 * WJPC 2024: the qualification (60 min, PUZZLE_500_01 + PUZZLE_500_02) holds three finished times of 29:40-32:00;
 * PUZZLE_500_05 is in no round of the event.
 */
final class UnfinishedTypedTimeLimitTest extends KernelTestCase
{
    private const string USER = PlayerFixture::PLAYER_REGULAR_USER_ID;

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testWithoutARoundForThePuzzleTheTypedLimitIsTheResults(): void
    {
        $timeId = $this->add(puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 75);

        self::assertSame([
            'competition_id' => CompetitionFixture::COMPETITION_WJPC_2024,
            'competition_round_id' => null,
            'pieces_placed' => 479,
            'time_limit_seconds' => 4500,
            'seconds_spent' => 4500,
            'finished_later_seconds' => null,
        ], $this->row($timeId));
    }

    public function testWithoutARoundAndWithoutATypedLimitItIsRefusedOnTheLimit(): void
    {
        $this->assertRefused(UnfinishedResultNeedsTypedTimeLimit::class, fn (UuidInterface $id) => $this->add(id: $id, puzzleId: PuzzleFixture::PUZZLE_500_05));
    }

    public function testATypedLimitOutsideOneToSixHundredMinutesIsRefused(): void
    {
        $this->assertRefused(UnfinishedResultNeedsTypedTimeLimit::class, fn (UuidInterface $id) => $this->add(id: $id, puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 0));
        $this->assertRefused(UnfinishedResultNeedsTypedTimeLimit::class, fn (UuidInterface $id) => $this->add(id: $id, puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 601));
        $this->assertRefused(UnfinishedResultNeedsTypedTimeLimit::class, fn (UuidInterface $id) => $this->add(id: $id, puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: -5));
    }

    public function testFinishingLaterWorksWithATypedLimit(): void
    {
        $timeId = $this->add(puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 75, totalTime: '1:20:00');

        $row = $this->row($timeId);
        self::assertSame(4500, $row['time_limit_seconds']);
        self::assertSame(4800, $row['finished_later_seconds']);
        self::assertSame(4800, $row['seconds_spent']);
    }

    public function testATotalWithinTheTypedLimitIsRefused(): void
    {
        $this->assertRefused(UnfinishedTotalTimeWithinLimit::class, fn (UuidInterface $id) => $this->add(id: $id, puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 75, totalTime: '1:15:00'));
    }

    public function testATypedLimitIsIgnoredWhenTheRoundHasOne(): void
    {
        $timeId = $this->add(timeLimitMinutes: 90);

        self::assertSame(3600, $this->row($timeId)['time_limit_seconds']);
        self::assertSame(['minutes_limit' => 60, 'filled_by' => null, 'filled_at' => null], $this->qualification());
    }

    public function testARoundWithoutALimitTakesTheTypedOneAndRecordsWhoTypedIt(): void
    {
        $this->qualificationWithoutLimit();

        $timeId = $this->add(timeLimitMinutes: 60);

        $row = $this->row($timeId);
        self::assertSame(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $row['competition_round_id']);
        self::assertSame(3600, $row['time_limit_seconds']);

        $round = $this->qualification();
        self::assertSame(60, $round['minutes_limit']);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $round['filled_by']);
        self::assertNotNull($round['filled_at']);
    }

    public function testTheRoundTakesTheLimitOnceAndTheNextPlayerIsGivenIt(): void
    {
        $this->qualificationWithoutLimit();
        $this->add(timeLimitMinutes: 60);

        // Another player typing something else: the round has a limit now - theirs is ignored, never overwriting it
        $secondId = $this->add(timeLimitMinutes: 45, userId: PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID);

        self::assertSame(3600, $this->row($secondId)['time_limit_seconds']);
        $round = $this->qualification();
        self::assertSame(60, $round['minutes_limit']);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $round['filled_by']);
    }

    public function testALimitPuttingMostFinishedTimesOverItStaysOnTheResultAndAsksAPersonToLook(): void
    {
        $this->qualificationWithoutLimit();
        $logs = $this->captureLogs();

        // 30 minutes: two of the three finished times (30:50, 32:00) would be over it - almost surely a typo
        $timeId = $this->add(timeLimitMinutes: 30, piecesPlaced: 400);

        self::assertSame(1800, $this->row($timeId)['time_limit_seconds']);
        self::assertSame(['minutes_limit' => null, 'filled_by' => null, 'filled_at' => null], $this->qualification());

        $warnings = array_values(array_filter(
            $logs->getRecords(),
            static fn (LogRecord $record): bool => $record->level === Level::Warning && str_contains($record->message, 'kept on the result only'),
        ));
        self::assertCount(1, $warnings);
        self::assertSame(['finished' => 3, 'over' => 2], ['finished' => $warnings[0]->context['finished'], 'over' => $warnings[0]->context['over']]);
    }

    public function testAKeptLimitFollowsTheRoundOnceTheOrganiserSetsIt(): void
    {
        $this->qualificationWithoutLimit();
        $timeId = $this->add(timeLimitMinutes: 30, piecesPlaced: 400);

        $this->organiserSetsQualificationLimit(60);

        self::assertSame(3600, $this->row($timeId)['time_limit_seconds']);
        self::assertSame(3600, $this->row($timeId)['seconds_spent']);
    }

    public function testTheOrganisersSaveMakesTheLimitTheirs(): void
    {
        $this->qualificationWithoutLimit();
        $this->add(timeLimitMinutes: 60);

        $this->organiserSetsQualificationLimit(60);

        self::assertSame(['minutes_limit' => 60, 'filled_by' => null, 'filled_at' => null], $this->qualification());
    }

    public function testAnOrganiserEditKeepingTheLimitKeepsWhoTypedIt(): void
    {
        $this->qualificationWithoutLimit();
        $this->add(timeLimitMinutes: 60);

        // A partial update (the internal API's PATCH) that keeps the limit as it is
        $this->organiserSetsQualificationLimit(1, keepLimit: true);

        $round = $this->qualification();
        self::assertSame(60, $round['minutes_limit']);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $round['filled_by']);
    }

    public function testAPairAtAnEventWithoutAPairsRoundTypesItsLimit(): void
    {
        $timeId = $this->add(timeLimitMinutes: 90, groupPlayers: ['Anna Guest']);

        $row = $this->row($timeId);
        self::assertNull($row['competition_round_id']);
        self::assertSame(5400, $row['time_limit_seconds']);
        self::assertSame('duo', $this->database->fetchOne('SELECT puzzling_type FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]));
        // The solo qualification is no pair's round - its limit is untouched
        self::assertSame(60, $this->qualification()['minutes_limit']);
    }

    public function testAnImportedEventsRoundWithoutALimitIsNeverTypedFor(): void
    {
        $this->qualificationWithoutLimit();
        ImportedEventSeeding::markImported(self::getContainer()->get(EntityManagerInterface::class), CompetitionFixture::COMPETITION_WJPC_2024);

        $this->assertRefused(UnfinishedResultNeedsTimeLimit::class, fn (UuidInterface $id) => $this->add(id: $id, timeLimitMinutes: 60));
        $this->assertRefused(UnfinishedResultNeedsTimeLimit::class, fn (UuidInterface $id) => $this->add(id: $id, puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 60));
        self::assertNull($this->qualification()['minutes_limit']);
    }

    public function testAnEditKeepsTheStoredLimitWhileItStaysWhereItWasRecorded(): void
    {
        $timeId = $this->add(puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 75);

        // My data and API clients send no limit: the one the result was recorded under stays
        $this->edit($timeId, puzzleId: PuzzleFixture::PUZZLE_500_05, piecesPlaced: 480);

        $row = $this->row($timeId);
        self::assertSame(480, $row['pieces_placed']);
        self::assertSame(4500, $row['time_limit_seconds']);
    }

    public function testAnEditWithAnotherTypedLimitChangesIt(): void
    {
        $timeId = $this->add(puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 75);

        $this->edit($timeId, puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 90);

        self::assertSame(5400, $this->row($timeId)['time_limit_seconds']);
        self::assertSame(5400, $this->row($timeId)['seconds_spent']);
    }

    public function testAnEditIntoARoundWithALimitTakesTheRounds(): void
    {
        $timeId = $this->add(puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 75);

        // Moved to the qualification's puzzle: its 60 minutes, never the 75 typed for the other one
        $this->edit($timeId, puzzleId: PuzzleFixture::PUZZLE_500_02);

        $row = $this->row($timeId);
        self::assertSame(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, $row['competition_round_id']);
        self::assertSame(3600, $row['time_limit_seconds']);
    }

    public function testAnEditMovingToAnotherRoundWithoutALimitNeedsItTypedAgain(): void
    {
        $timeId = $this->add();
        $this->qualificationWithoutLimit(keepResultLimits: true);

        // A pair now: no pairs round - the solo round's limit is never carried over
        $this->assertRefused(UnfinishedResultNeedsTypedTimeLimit::class, fn () => $this->edit($timeId, puzzleId: PuzzleFixture::PUZZLE_500_02, groupPlayers: ['Anna Guest']));
    }

    public function testARoundCreatedLaterTakesTheLimitOfTheResultsItLinks(): void
    {
        $timeId = $this->add(puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 75);

        // The organiser adds a round for the puzzle later, without a limit - the reconcile links the result to it
        $roundId = Uuid::uuid7();
        $this->messageBus->dispatch(new AddCompetitionRound(
            roundId: $roundId,
            competitionId: CompetitionFixture::COMPETITION_WJPC_2024,
            name: 'Late Round',
            minutesLimit: null,
            startsAt: RoundTimezone::toInstant('2024-07-02 10:00', 'Europe/Prague'),
            timezone: 'Europe/Prague',
            badgeBackgroundColor: null,
            badgeTextColor: null,
            category: RoundCategory::Solo,
        ));
        $this->messageBus->dispatch(new SetCompetitionRoundPuzzles($roundId->toString(), [PuzzleFixture::PUZZLE_500_05]));

        self::assertSame($roundId->toString(), $this->row($timeId)['competition_round_id']);
        self::assertSame(
            ['minutes_limit' => 75, 'filled_by' => PlayerFixture::PLAYER_REGULAR],
            $this->database->fetchAssociative('SELECT minutes_limit, minutes_limit_filled_by_id AS filled_by FROM competition_round WHERE id = :id', ['id' => $roundId->toString()]),
        );
    }

    public function testARoundCreatedLaterIsNotFilledByDisagreeingLimits(): void
    {
        $this->add(puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 75);
        $this->add(puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 90, userId: PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID);

        $roundId = Uuid::uuid7();
        $this->messageBus->dispatch(new AddCompetitionRound(
            roundId: $roundId,
            competitionId: CompetitionFixture::COMPETITION_WJPC_2024,
            name: 'Late Round',
            minutesLimit: null,
            startsAt: RoundTimezone::toInstant('2024-07-02 10:00', 'Europe/Prague'),
            timezone: 'Europe/Prague',
            badgeBackgroundColor: null,
            badgeTextColor: null,
            category: RoundCategory::Solo,
        ));
        $this->messageBus->dispatch(new SetCompetitionRoundPuzzles($roundId->toString(), [PuzzleFixture::PUZZLE_500_05]));

        // 75 or 90? Nobody can tell - the round stays without a limit until its organiser says
        self::assertNull($this->database->fetchOne('SELECT minutes_limit FROM competition_round WHERE id = :id', ['id' => $roundId->toString()]));
    }

    // --- Review fixes (PR #510) ---

    public function testATypedLimitIsMarkedTypedUntilARoundTakesIt(): void
    {
        $roundless = $this->add(puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 75);
        self::assertTrue($this->typed($roundless));

        $this->qualificationWithoutLimit();
        $filled = $this->add(timeLimitMinutes: 60);
        // The round took it - the round's limit from now on
        self::assertFalse($this->typed($filled));

        $withRoundsLimit = $this->add(userId: PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID);
        self::assertFalse($this->typed($withRoundsLimit));
    }

    public function testAnOrganiserClearingALimitIsNeverRefilledByTheReconcile(): void
    {
        // An unfinished result recorded under the organiser's 60 minutes
        $timeId = $this->add();
        $this->database->executeStatement('UPDATE competition_round SET minutes_limit = NULL WHERE id = :id', ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);

        // The 15-minute cron (no scope) and the competition's own reconcile
        $reconciler = self::getContainer()->get(RoundResultsReconciler::class);
        $reconciler->reconcile();
        $reconciler->reconcile(Uuid::fromString(CompetitionFixture::COMPETITION_WJPC_2024));

        self::assertSame(['minutes_limit' => null, 'filled_by' => null, 'filled_at' => null], $this->qualification());
        self::assertSame(3600, $this->row($timeId)['time_limit_seconds']);
    }

    public function testAResultReLinkedFromALimitedRoundNeverGivesAnotherRoundThatLimit(): void
    {
        $timeId = $this->add();

        // The organiser moves the puzzle into a new round without a limit - the reconcile re-links the result there
        $this->messageBus->dispatch(new SetCompetitionRoundPuzzles(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, [PuzzleFixture::PUZZLE_500_01]));
        $lateRound = $this->lateRound(minutesLimit: null, puzzleId: PuzzleFixture::PUZZLE_500_02);

        self::assertSame($lateRound, $this->row($timeId)['competition_round_id']);
        self::assertNull($this->database->fetchOne('SELECT minutes_limit FROM competition_round WHERE id = :id', ['id' => $lateRound]));
    }

    public function testAReconcileLinkingNothingNewRunsNoMoreStatements(): void
    {
        $this->add(puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 75);
        /** @var DebugDataHolder $debug */
        $debug = self::getContainer()->get('doctrine.debug_data_holder');
        $debug->reset();

        self::getContainer()->get(RoundResultsReconciler::class)->reconcile();

        // The link and the unlink statement - the typed-limit step only for results this run newly linked
        $statements = $debug->getData()['default'] ?? [];
        self::assertIsArray($statements);
        self::assertCount(2, $statements);
    }

    public function testARoundlessResultLinkedToARoundWithALimitFollowsIt(): void
    {
        $timeId = $this->add(puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 75);

        $lateRound = $this->lateRound(minutesLimit: 90, puzzleId: PuzzleFixture::PUZZLE_500_05);

        $row = $this->row($timeId);
        self::assertSame($lateRound, $row['competition_round_id']);
        self::assertSame(5400, $row['time_limit_seconds']);
        self::assertSame(5400, $row['seconds_spent']);
        self::assertFalse($this->typed($timeId));
        // The round's limit stays the organiser's
        self::assertSame(90, $this->database->fetchOne('SELECT minutes_limit FROM competition_round WHERE id = :id', ['id' => $lateRound]));
    }

    public function testARoundlessResultFinishedLaterWithinTheRoundsLimitKeepsItsOwn(): void
    {
        // Finished in 1:20 under a typed 75 - the round's 90 would put that total within the limit: kept as recorded
        $timeId = $this->add(puzzleId: PuzzleFixture::PUZZLE_500_05, timeLimitMinutes: 75, totalTime: '1:20:00');

        $this->lateRound(minutesLimit: 90, puzzleId: PuzzleFixture::PUZZLE_500_05);

        self::assertSame(4500, $this->row($timeId)['time_limit_seconds']);
        self::assertSame(4800, $this->row($timeId)['seconds_spent']);
    }

    public function testTheSecondWriterFindsTheLimitAlreadySetAndAdoptsIt(): void
    {
        $this->qualificationWithoutLimit();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $fill = self::getContainer()->get(RoundTimeLimitFromResult::class);
        $player = $entityManager->find(Player::class, PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($player);

        $entityManager->wrapInTransaction(function () use ($entityManager, $fill, $player): void {
            // This save read the round without a limit ...
            $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
            self::assertNull($round->minutesLimit);

            // ... meanwhile another save gave it 45 minutes and committed
            $this->database->executeStatement('UPDATE competition_round SET minutes_limit = 45 WHERE id = :id', ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);

            // Under the lock the round is read again: it has a limit - the result is recorded under it, nothing filled
            $fill->lockUnknownLimit($round);
            self::assertSame(45, $round->minutesLimit);
            self::assertFalse($fill->fill($round, 60, $player, new DateTimeImmutable('2026-11-30 12:00:00')));
            $entityManager->flush();
        });

        self::assertSame(['minutes_limit' => 45, 'filled_by' => null, 'filled_at' => null], $this->qualification());
    }

    public function testTheTypoGuardLeavesOutTheResultBeingSaved(): void
    {
        $this->qualificationWithoutLimit();
        $count = self::getContainer()->get(CountRoundFinishedTimesOverLimit::class);
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
        $ownFinished = $this->database->fetchOne(
            'SELECT id FROM puzzle_solving_time WHERE competition_round_id = :id AND seconds_to_solve = 1920',
            ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION],
        );
        self::assertIsString($ownFinished);

        self::assertSame(['finished' => 3, 'over' => 2], $count->forRound($round, 30));
        // An edit turning that finished time unfinished: it is not one of the round's finished times any more
        self::assertSame(['finished' => 2, 'over' => 1], $count->forRound($round, 30, $ownFinished));
    }

    private function typed(string $timeId): bool
    {
        $typed = $this->database->fetchOne('SELECT time_limit_typed FROM puzzle_solving_time WHERE id = :id', ['id' => $timeId]);
        self::assertIsBool($typed);

        return $typed;
    }

    private function lateRound(null|int $minutesLimit, string $puzzleId): string
    {
        $roundId = Uuid::uuid7();
        $this->messageBus->dispatch(new AddCompetitionRound(
            roundId: $roundId,
            competitionId: CompetitionFixture::COMPETITION_WJPC_2024,
            name: 'Late Round',
            minutesLimit: $minutesLimit,
            startsAt: RoundTimezone::toInstant('2024-07-02 10:00', 'Europe/Prague'),
            timezone: 'Europe/Prague',
            badgeBackgroundColor: null,
            badgeTextColor: null,
            category: RoundCategory::Solo,
        ));
        $this->messageBus->dispatch(new SetCompetitionRoundPuzzles($roundId->toString(), [$puzzleId]));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $roundId->toString();
    }

    /**
     * @param array<string> $groupPlayers
     */
    private function add(
        null|UuidInterface $id = null,
        string $puzzleId = PuzzleFixture::PUZZLE_500_02,
        int $piecesPlaced = 479,
        null|string $totalTime = null,
        null|int $timeLimitMinutes = null,
        array $groupPlayers = [],
        string $userId = self::USER,
    ): string {
        $id ??= Uuid::uuid7();

        $this->messageBus->dispatch(new AddUnfinishedPuzzleSolvingTime(
            timeId: $id,
            userId: $userId,
            puzzleId: $puzzleId,
            competitionId: CompetitionFixture::COMPETITION_WJPC_2024,
            piecesPlaced: $piecesPlaced,
            totalTime: $totalTime,
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: $groupPlayers,
            finishedAt: new DateTimeImmutable('2024-07-01'),
            firstAttempt: false,
            unboxed: false,
            timeLimitMinutes: $timeLimitMinutes,
        ));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $id->toString();
    }

    /**
     * @param array<string> $groupPlayers
     */
    private function edit(string $timeId, string $puzzleId, int $piecesPlaced = 479, null|int $timeLimitMinutes = null, array $groupPlayers = []): void
    {
        $this->messageBus->dispatch(new EditUnfinishedPuzzleSolvingTime(
            currentUserId: self::USER,
            puzzleSolvingTimeId: $timeId,
            competitionId: CompetitionFixture::COMPETITION_WJPC_2024,
            piecesPlaced: $piecesPlaced,
            totalTime: null,
            comment: null,
            groupPlayers: $groupPlayers,
            finishedAt: new DateTimeImmutable('2024-07-01'),
            finishedPuzzlesPhoto: null,
            firstAttempt: false,
            unboxed: false,
            puzzleId: $puzzleId,
            timeLimitMinutes: $timeLimitMinutes,
        ));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function qualificationWithoutLimit(bool $keepResultLimits = false): void
    {
        $this->database->executeStatement('UPDATE competition_round SET minutes_limit = NULL WHERE id = :id', ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION]);

        if ($keepResultLimits === false) {
            // Nothing unfinished in it before the test's own results
            self::assertFalse($this->database->fetchOne(
                'SELECT 1 FROM puzzle_solving_time WHERE competition_round_id = :id AND pieces_placed IS NOT NULL',
                ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION],
            ));
        }
    }

    private function organiserSetsQualificationLimit(int $minutesLimit, bool $keepLimit = false): void
    {
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);

        $this->messageBus->dispatch(new EditCompetitionRound(
            roundId: CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION,
            competitionId: CompetitionFixture::COMPETITION_WJPC_2024,
            name: $round->name,
            minutesLimit: $minutesLimit,
            startsAt: $round->startsAt,
            timezone: $round->displayTimezone(),
            badgeBackgroundColor: $round->badgeBackgroundColor,
            badgeTextColor: $round->badgeTextColor,
            category: $round->category,
            resultsLink: $round->resultsLink,
            keepFields: $keepLimit ? ['minutesLimit'] : [],
        ));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    /**
     * @return array{minutes_limit: null|int, filled_by: null|string, filled_at: null|string}
     */
    private function qualification(): array
    {
        /** @var array{minutes_limit: null|int, filled_by: null|string, filled_at: null|string}|false $round */
        $round = $this->database->fetchAssociative(
            'SELECT minutes_limit, minutes_limit_filled_by_id AS filled_by, minutes_limit_filled_at AS filled_at FROM competition_round WHERE id = :id',
            ['id' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION],
        );
        self::assertIsArray($round);

        return $round;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $timeId): array
    {
        $row = $this->database->fetchAssociative(
            'SELECT competition_id, competition_round_id, pieces_placed, time_limit_seconds, seconds_spent, finished_later_seconds
            FROM puzzle_solving_time WHERE id = :id',
            ['id' => $timeId],
        );
        self::assertIsArray($row);

        return $row;
    }

    private function captureLogs(): TestHandler
    {
        $handler = new TestHandler();
        self::getContainer()->get('logger')->pushHandler($handler);

        return $handler;
    }

    /**
     * @param class-string<Throwable> $expected
     * @param callable(UuidInterface): mixed $action
     */
    private function assertRefused(string $expected, callable $action): void
    {
        $id = Uuid::uuid7();

        try {
            $action($id);
            self::fail('Expected ' . $expected);
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf($expected, $exception->getPrevious());
        }

        self::assertFalse($this->database->fetchOne('SELECT 1 FROM puzzle_solving_time WHERE id = :id', ['id' => $id->toString()]));
    }
}
