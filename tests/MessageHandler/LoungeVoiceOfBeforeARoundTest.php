<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Message\AllowLiveVideoVoice;
use SpeedPuzzling\Web\Message\AskToSpeak;
use SpeedPuzzling\Web\Message\CancelRoundStart;
use SpeedPuzzling\Web\Message\ChangeOnlineLounge;
use SpeedPuzzling\Web\Message\ResetRoundStopwatch;
use SpeedPuzzling\Web\Message\ScheduleRoundStart;
use SpeedPuzzling\Web\Message\ShowLoungeCamera;
use SpeedPuzzling\Web\Message\StopRoundStopwatch;
use SpeedPuzzling\Web\Results\LoungeVoiceAnswer;
use SpeedPuzzling\Web\Services\Api\ApiRoundStopwatchActions;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeSolvingAgain;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\Lounge\LoungeVoices;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\ScheduledStartKind;
use SpeedPuzzling\Web\Tests\SharedAnswersOnTheirOwnCache;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * A lounge microphone never comes back by itself after a round (docs/features/online-competitions/venue-parts.md §4,
 * LoungeAccess::countingAmong()): one opened before a round its person is entered in counts no longer from a minute before
 * the start on - nobody hears it, their own page does not send it, it holds no place - whatever anybody else does.
 *
 * Another online round of the event was this morning, so the lounge is open while Olivia and Arthur wait for theirs; Nora is
 * not in it. The clock moves as the organiser's pages move it (ApiRoundStopwatchActions).
 *
 * @phpstan-import-type LoungeVenueAnswer from LoungeVenue
 */
final class LoungeVoiceOfBeforeARoundTest extends KernelTestCase
{
    use SharedAnswersOnTheirOwnCache;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string NORA = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;
    private const string HOST = PlayerFixture::PLAYER_ADMIN;

    private Connection $connection;
    private EntityManagerInterface $entityManager;
    private MockClock $clock;
    /** @var array<string, true> whose pages are open in the lounge */
    private array $here = [];

    protected function setUp(): void
    {
        self::bootKernel();
        // Never the people or the board an earlier test of this worker left in the on-disk cache (SharedAnswersOnTheirOwnCache)
        self::giveSharedAnswersTheirOwnCache();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        /** @var ClockInterface $clock */
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(MockClock::class, $clock);
        $this->clock = $clock;
        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 12:30:00', stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => self::ROUND],
        );
        // Nobody's entry is held by a device
        $this->connection->executeStatement('UPDATE online_entry SET active_device_id = NULL');
        $this->entityManager->clear();
        $this->anotherRound('Morning', '-150 minutes');
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function whateverOthersDo(): iterable
    {
        yield 'nobody else asks meanwhile' => [false];
        yield 'somebody else asks meanwhile' => [true];
    }

    #[DataProvider('whateverOthersDo')]
    public function testAfterTheirDoneItWaitsForATap(bool $somebodyAsks): void
    {
        $this->ask(self::OLIVIA);
        $this->ask(self::NORA);
        $this->clock->modify('+5 minutes');
        self::assertSame([self::OLIVIA, self::NORA], $this->counting());

        $this->startIn(10);
        self::assertSame([self::NORA], $this->counting(), 'the countdown');
        $this->clock->modify('+20 minutes');
        self::assertSame([self::NORA], $this->counting(), 'solving');

        if ($somebodyAsks) {
            $this->ask($this->guest('Late Guest'));
        }

        $this->done(self::OLIVIA);
        self::assertNotContains(self::OLIVIA, $this->counting(), 'after the Done');
        self::assertContains(self::NORA, $this->counting(), 'not in the round: never off');

        $this->clock->modify('+50 minutes');
        self::assertNotContains(self::OLIVIA, $this->counting(), 'the round is over');
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask(self::OLIVIA));
        self::assertContains(self::OLIVIA, $this->counting(), 'their own tap');
    }

    /**
     * It holds no place and lets no camera in either; a host's "Let speak" opens it without a further tap
     */
    public function testItHoldsNoPlaceUntilAHostLetsThemSpeak(): void
    {
        foreach (range(1, LoungeVoices::MAX_OPEN - 1) as $number) {
            $this->ask($this->guest('Lounge Guest ' . $number));
        }

        $this->ask(self::OLIVIA);
        $this->startIn(10);
        $this->clock->modify('+20 minutes');
        $this->done(self::OLIVIA);

        $this->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->day()->scope, OnlineModerationActionType::HandsOnly, self::HOST));
        self::assertSame('hands_only', $this->refusalOf(new ShowLoungeCamera(self::COMPETITION, $this->day()->scope, self::ROUND, self::OLIVIA, 'p:' . self::OLIVIA, 'olivias-phone')));
        $this->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->day()->scope, OnlineModerationActionType::HandsFree, self::HOST));

        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask($this->guest('Late Guest')), 'the twelfth place is free');
        self::assertSame(LoungeVoiceAnswer::HAND, $this->ask(self::OLIVIA), 'and then there is none');
        self::assertNotContains(self::OLIVIA, $this->counting());

        $this->dispatch($this->letSpeak(self::OLIVIA));
        self::assertContains(self::OLIVIA, $this->counting());
        self::assertSame([], $this->venue()['hands']);
    }

    /**
     * Let in while they solve, it would open by itself at their Done: the host is told, the raised hand stays - also with the
     * microphone of before still in the database
     */
    public function testAHostLetsNobodySpeakWhoSolves(): void
    {
        $this->ask(self::OLIVIA);
        $this->ask(self::ARTHUR, handOnly: true);
        $this->startIn(10);

        foreach (['the countdown' => 0, 'solving' => 1200] as $when => $seconds) {
            $this->clock->sleep($seconds);
            self::assertSame('still_solving', $this->refusalOf($this->letSpeak(self::OLIVIA)), $when);
            self::assertSame('still_solving', $this->refusalOf($this->letSpeak(self::ARTHUR)), $when);
        }

        self::assertSame([self::ARTHUR], $this->venue()['hands']);
        $this->done(self::OLIVIA);
        $this->done(self::ARTHUR);
        self::assertSame([], $this->counting());

        $this->dispatch($this->letSpeak(self::OLIVIA));
        $this->dispatch($this->letSpeak(self::ARTHUR));
        self::assertEqualsCanonicalizing([self::OLIVIA, self::ARTHUR], $this->counting());
    }

    /**
     * One taps Done for both - and takes it back: both are solving again, also whoever opened the microphone in between
     */
    public function testNeitherOfAPairIsOnAgainByItself(): void
    {
        $team = Uuid::uuid7()->toString();
        $this->connection->executeStatement("UPDATE competition_round SET category = 'duo', team_size = 2 WHERE id = :round", ['round' => self::ROUND]);
        $this->connection->executeStatement('INSERT INTO competition_team (id, round_id, name) VALUES (:id, :round, :name)', ['id' => $team, 'round' => self::ROUND, 'name' => 'Two Corners']);
        $this->connection->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE round_id = :round AND participant_id IN (:olivia, :arthur)', ['team' => $team, 'round' => self::ROUND, 'olivia' => self::OLIVIA, 'arthur' => self::ARTHUR]);
        $this->changed();
        $this->ask(self::OLIVIA);
        $this->ask(self::ARTHUR);
        $this->startIn(10);
        $this->clock->modify('+20 minutes');
        self::assertSame([], $this->counting());

        $this->done(self::OLIVIA, self::ARTHUR);
        self::assertSame([], $this->counting());
        $this->ask(self::ARTHUR);
        self::assertSame([self::ARTHUR], $this->counting());

        $this->done(null, self::OLIVIA, self::ARTHUR);
        self::getContainer()->get(LoungeSolvingAgain::class)->check(self::getContainer()->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED));
        $this->clock->modify('+1 minute');
        $this->done(self::OLIVIA, self::ARTHUR);
        self::assertSame([], $this->counting(), 'the second Done');
    }

    /**
     * A start taken back or moved away leaves no trace on the round - what it switched off stays off
     *
     * @return iterable<string, array{int, Closure(MockClock): (CancelRoundStart|StopRoundStopwatch|ScheduleRoundStart|ResetRoundStopwatch)}>
     */
    public static function startsTakenBack(): iterable
    {
        yield 'the countdown is called off' => [5, static fn (): CancelRoundStart => new CancelRoundStart(self::ROUND, self::HOST)];
        yield 'and stopped' => [5, static fn (): StopRoundStopwatch => new StopRoundStopwatch(self::ROUND)];
        yield 'and moved an hour' => [5, static fn (MockClock $clock): ScheduleRoundStart => new ScheduleRoundStart(self::ROUND, self::second($clock, 3600), self::HOST, kind: ScheduledStartKind::Moment)];
        yield 'a Reset while they solve' => [600, static fn (): ResetRoundStopwatch => new ResetRoundStopwatch(self::ROUND, self::COMPETITION)];
    }

    /**
     * @param Closure(MockClock): (CancelRoundStart|StopRoundStopwatch|ScheduleRoundStart|ResetRoundStopwatch) $action
     */
    #[DataProvider('startsTakenBack')]
    public function testAStartTakenBackBringsNoMicrophoneBack(int $secondsLater, Closure $action): void
    {
        $this->ask(self::OLIVIA);
        $this->ask(self::NORA);
        $this->clock->modify('+5 minutes');
        $this->startIn(30);
        $this->clock->sleep($secondsLater);
        self::assertSame([self::NORA], $this->counting());

        $this->actions()->dispatch($action($this->clock));
        $this->changed();
        self::assertSame([self::NORA], $this->counting());
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask(self::OLIVIA), 'a tap opens it again');
        self::assertContains(self::OLIVIA, $this->counting());
    }

    /**
     * Off a minute before the start, not before: a start planned for later and called off changes nothing
     */
    public function testAStartFarAheadSwitchesNothingOff(): void
    {
        $this->ask(self::OLIVIA);
        $this->startIn(3600, ScheduledStartKind::Moment);
        self::assertSame([self::OLIVIA], $this->counting());
        $this->actions()->dispatch(new CancelRoundStart(self::ROUND, self::HOST));
        $this->changed();
        self::assertSame([self::OLIVIA], $this->counting());
    }

    /**
     * Two rounds at once: their Done of one is not the end of the other
     */
    public function testRoundsInParallel(): void
    {
        $other = $this->anotherRound('Beside', '+30 minutes');
        $this->connection->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id, result_did_not_start) VALUES (gen_uuid_v7(), :olivia, :round, false)', ['olivia' => self::OLIVIA, 'round' => $other]);
        $this->changed();
        $this->ask(self::OLIVIA);
        $this->ask(self::ARTHUR);
        $this->clock->modify('+5 minutes');
        $this->startIn(10);
        $this->startIn(10, round: $other);
        $this->clock->modify('+20 minutes');

        $this->done(self::OLIVIA);
        self::assertSame('still_solving', $this->refusalOf($this->asking(self::OLIVIA, $other)));
        $this->actions()->dispatch(new StopRoundStopwatch($other));
        $this->changed();
        self::assertSame([], $this->counting(), 'both are over for her');
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask(self::OLIVIA));
        self::assertSame([self::OLIVIA], $this->counting());
    }

    /**
     * Whose microphone counts: the list the pages show and the one their video plays say the same
     *
     * @return list<string>
     */
    private function counting(): array
    {
        $venue = $this->venue();
        self::assertSame(
            array_values(array_unique(['h:*', ...self::sorted(array_map(static fn (string $id): string => 'p:' . $id, $venue['voices']))])),
            $venue['heard'],
        );

        return $venue['voices'];
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    private static function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }

    /**
     * @return LoungeVenueAnswer
     */
    private function venue(): array
    {
        $this->entityManager->clear();
        $this->pagesBeat();

        return self::getContainer()->get(LoungeVenue::class)->compute($this->day());
    }

    /**
     * Everybody who asked stays on their page - a voice without one would be gone anyway (LiveVideoVoices)
     */
    private function pagesBeat(): void
    {
        foreach (array_keys($this->here) as $participantId) {
            self::getContainer()->get(OnlinePresence::class)->seen(self::COMPETITION, $participantId, 'page-' . $participantId, RoundClock::milliseconds($this->clock->now()));
        }
    }

    private function day(): LoungeDay
    {
        $round = $this->entityManager->find(CompetitionRound::class, self::ROUND);
        self::assertNotNull($round);
        $day = self::getContainer()->get(LoungeDays::class)->ofRound($round);
        self::assertNotNull($day);

        return $day;
    }

    private function actions(): ApiRoundStopwatchActions
    {
        return self::getContainer()->get(ApiRoundStopwatchActions::class);
    }

    private function startIn(int $seconds, ScheduledStartKind $kind = ScheduledStartKind::Countdown, string $round = self::ROUND): void
    {
        $this->entityManager->clear();
        $this->actions()->dispatch(new ScheduleRoundStart($round, self::second($this->clock, $seconds), self::HOST, kind: $kind));
        $this->changed();
    }

    private static function second(MockClock $clock, int $seconds): \DateTimeImmutable
    {
        $now = $clock->now();

        return $now->setTimestamp($now->getTimestamp() + $seconds);
    }

    private function ask(string $participantId, bool $handOnly = false): string
    {
        $this->here[$participantId] = true;
        $this->pagesBeat();
        $answer = $this->dispatch($this->asking($participantId, handOnly: $handOnly));
        self::assertInstanceOf(LoungeVoiceAnswer::class, $answer);

        return $answer->status;
    }

    private function asking(string $participantId, string $round = self::ROUND, bool $handOnly = false): AskToSpeak
    {
        return new AskToSpeak(self::COMPETITION, $this->day()->scope, $round, $participantId, 'p:' . $participantId, $participantId, $handOnly);
    }

    private function letSpeak(string $participantId): AllowLiveVideoVoice
    {
        return new AllowLiveVideoVoice(self::COMPETITION, $this->day()->scope, 'p:' . $participantId, self::HOST, $participantId, self::ROUND, $participantId);
    }

    private function refusalOf(object $message): null|string
    {
        try {
            $this->dispatch($message);

            return null;
        } catch (HandlerFailedException $failed) {
            $refused = $failed->getPrevious();
            self::assertInstanceOf(LoungeRefused::class, $refused);

            return $refused->reason;
        } finally {
            $this->entityManager->clear();
        }
    }

    private function dispatch(object $message): mixed
    {
        $envelope = self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
        $this->entityManager->clear();

        return $envelope->last(HandledStamp::class)?->getResult();
    }

    /**
     * Their time stands on the live board - with null first: taken back for these people
     */
    private function done(null|string ...$participantIds): void
    {
        $seconds = in_array(null, $participantIds, true) ? null : 900;

        foreach (array_filter($participantIds) as $participantId) {
            $this->connection->executeStatement('UPDATE competition_participant_round SET result_seconds = :seconds WHERE participant_id = :id AND round_id = :round', ['seconds' => $seconds, 'id' => $participantId, 'round' => self::ROUND]);
        }

        // A pair's time is its team's
        $this->connection->executeStatement('UPDATE competition_team SET result_seconds = :seconds WHERE round_id = :round', ['seconds' => $seconds, 'round' => self::ROUND]);
        $this->changed();
    }

    /**
     * Written past the application: what it keeps for a moment is read anew
     */
    private function changed(): void
    {
        $this->entityManager->clear();
        self::getContainer()->get(OnlineBoard::class)->forget(self::ROUND);
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::COMPETITION);
    }

    private function anotherRound(string $name, string $startsAt): string
    {
        $round = $this->entityManager->find(CompetitionRound::class, self::ROUND);
        self::assertNotNull($round);
        $another = new CompetitionRound(id: Uuid::uuid7(), competition: $round->competition, name: $name, minutesLimit: 60, startsAt: $this->clock->now()->modify($startsAt));

        // An earlier one has run: a start opens the lounge, never the plan
        if ($another->startsAt < $this->clock->now()) {
            $another->startStopwatch($another->startsAt);
        }

        $this->entityManager->persist($another);
        $this->entityManager->persist(new OnlineRound(Uuid::uuid7(), $another, $this->clock->now()->modify('-7 days'), null));
        $this->entityManager->flush();
        $this->changed();

        return $another->id->toString();
    }

    private function guest(string $name): string
    {
        $competition = $this->entityManager->find(Competition::class, self::COMPETITION);
        self::assertNotNull($competition);
        $guest = new CompetitionParticipant(id: Uuid::uuid7(), name: $name, country: 'cz', competition: $competition, source: ParticipantSource::Imported);
        $this->entityManager->persist($guest);
        $this->entityManager->flush();
        $this->changed();

        return $guest->id->toString();
    }
}
