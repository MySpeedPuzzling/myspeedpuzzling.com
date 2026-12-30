<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Message\ChangeLoungeOpens;
use SpeedPuzzling\Web\Message\ChangeOnlineLounge;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\LoungeOpens;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * When the lounge of an online event day opens and for whom (venue-parts.md §4 "As built: when it opens"): a round's real
 * start opens it, never the planned one, and the event chooses between everybody, whoever has finished, and nobody.
 *
 * The fixture's round is planned for 11:30 and nobody has started it (TestClock: 12:00); a second one is planned for 14:00.
 * Olivia and Arthur are entered in the first, Olivia in the second too, Nora in none.
 */
final class LoungeOpensTest extends KernelTestCase
{
    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string SECOND = '018d0050-0000-7000-8000-00000000b002';
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string NORA = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;

    private Connection $connection;
    private EntityManagerInterface $entityManager;
    private MessageBusInterface $bus;
    private ClockInterface $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->bus = self::getContainer()->get(MessageBusInterface::class);
        $this->clock = self::getContainer()->get(ClockInterface::class);

        $first = $this->entityManager->find(CompetitionRound::class, self::ROUND);
        self::assertNotNull($first);
        $second = new CompetitionRound(id: Uuid::fromString(self::SECOND), competition: $first->competition, name: 'Second', minutesLimit: 60, startsAt: new DateTimeImmutable('2026-10-14 14:00:00'), category: $first->category);
        $this->entityManager->persist($second);
        $this->entityManager->persist(new OnlineRound(Uuid::uuid7(), $second, new DateTimeImmutable('2026-10-01 12:00:00'), null));
        $this->entityManager->flush();
        $this->connection->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (gen_uuid_v7(), :person, :round)', ['person' => self::OLIVIA, 'round' => self::SECOND]);
        $this->connection->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', minutes_limit = 60 WHERE id = :id", ['id' => self::ROUND]);
        $this->clockOf(self::ROUND, null);
    }

    public function testThePlannedStartOpensNothing(): void
    {
        self::assertFalse($this->day()->isOpenAt($this->clock->now()), 'planned half an hour ago, nobody started it');
        self::assertTrue($this->day()->isUnderWayAt($this->clock->now()), 'the Stage\'s hours follow the plan');
        self::assertSame(['closed', 'closed', 'closed'], $this->refusals());

        $this->clockOf(self::ROUND, 'scheduled', '12:10');
        self::assertFalse($this->day()->isOpenAt($this->clock->now()), 'the countdown');
        // First the entrants count as solving, then GO opens the lounge
        self::assertSame($this->ms('12:09'), $this->nextChangeAt());
        $this->later('+9 minutes 30 seconds');
        self::assertSame($this->ms('12:10'), $this->nextChangeAt());

        $this->later('+30 seconds');
        self::assertTrue($this->day()->isOpenAt($this->clock->now()), 'at GO');
        self::assertSame(['still_solving', 'still_solving', null], $this->refusals());

        $this->clockOf(self::ROUND, null);
        self::assertFalse($this->day()->isOpenAt($this->clock->now()), 'a Reset takes the start back');
    }

    public function testForWhoeverHasFinished(): void
    {
        $this->choose(LoungeOpens::Finished);
        self::assertSame(['closed', 'closed', 'closed'], $this->refusals());

        $this->clockOf(self::ROUND, 'running', '11:50');
        self::assertTrue($this->venueIsOpen());
        self::assertSame(['still_solving', 'still_solving', 'closed'], $this->refusals(), 'who is in no round of the day never finishes one');

        $this->resultOf(self::OLIVIA, 1500);
        self::assertSame([null, 'still_solving', 'closed'], $this->refusals(), 'her Done');
        $this->resultOf(self::OLIVIA, null);
        self::assertSame(['still_solving', 'still_solving', 'closed'], $this->refusals(), 'taken back');
        $this->resultOf(self::OLIVIA, 1500);

        $this->later('+55 minutes');
        self::assertSame([null, null, 'closed'], $this->refusals(), 'the time is up, Arthur reported nothing');

        // Between the rounds it stays theirs, the next one takes only its own people out
        $this->clockOf(self::SECOND, 'running', '12:50');
        self::assertSame([null, null, 'closed'], $this->refusals());
        self::assertSame('still_solving', $this->refusalOf(self::OLIVIA, self::SECOND));
    }

    public function testTheExtraTimeIsNotOverEither(): void
    {
        $this->choose(LoungeOpens::Finished);
        $this->connection->executeStatement('UPDATE online_round SET extra_minutes = 20 WHERE round_id = :id', ['id' => self::ROUND]);
        $this->clockOf(self::ROUND, 'running', '10:55');
        self::assertSame(['still_solving', 'still_solving', 'closed'], $this->refusals());
        // Asked without the round of their link (the lists of cameras and voices)
        self::assertSame([self::OLIVIA, self::ARTHUR, self::NORA], $this->notFinished());

        $this->later('+15 minutes');
        self::assertSame([null, null, 'closed'], $this->refusals());
        self::assertSame([self::NORA], $this->notFinished());
    }

    public function testARoundWithoutATimeLimitIsOverWhenAHostStopsIt(): void
    {
        $this->choose(LoungeOpens::Finished);
        $this->connection->executeStatement('UPDATE competition_round SET minutes_limit = NULL WHERE id = :id', ['id' => self::ROUND]);
        $this->clockOf(self::ROUND, 'running', '11:30');
        self::assertSame([self::OLIVIA, self::ARTHUR, self::NORA], $this->notFinished());

        $this->clockOf(self::ROUND, 'stopped', '11:30', '11:59');
        self::assertSame([self::NORA], $this->notFinished());
    }

    public function testWhereTheEventHasNoLounge(): void
    {
        $this->choose(LoungeOpens::Nobody);
        $this->clockOf(self::ROUND, 'stopped', '11:30', '11:40');

        self::assertFalse($this->venueIsOpen());
        self::assertSame(['closed', 'closed', 'closed'], $this->refusals());
        self::assertTrue($this->day()->isUnderWayAt($this->clock->now()), 'the Stage has its hours all the same');
    }

    /**
     * "Keep the lounge closed" before the day began, taken back: its hours are the usual ones - only a lounge reopened after
     * it was there is kept open longer
     */
    public function testAHostKeepsItClosedAheadAndTakesItBack(): void
    {
        $usual = $this->day()->closesAt();
        self::assertSame('not_started', $this->day()->closedBecause($this->clock->now()));

        foreach ([[OnlineModerationActionType::CloseLounge, 'kept_closed'], [OnlineModerationActionType::ReopenLounge, 'not_started']] as [$act, $because]) {
            $this->bus->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->day()->scope, $act, PlayerFixture::PLAYER_ADMIN));
            $this->written();
            self::assertSame($because, $this->day()->closedBecause($this->clock->now()));
        }

        self::assertEquals($usual, $this->day()->closesAt());
        $this->clockOf(self::ROUND, 'running', '11:59');
        self::assertNull($this->day()->closedBecause($this->clock->now()));
    }

    /**
     * Changed in the evening: whom the lounge does not let in any more is not heard there either, the others stay
     */
    public function testAChangeInTheEveningClosesTheMicrophonesOfWhomItLeavesOut(): void
    {
        $this->clockOf(self::ROUND, 'running', '11:50');
        $this->resultOf(self::OLIVIA, 300);

        foreach ([self::OLIVIA, self::NORA] as $participantId) {
            $this->connection->executeStatement(
                "INSERT INTO live_video_voice (id, competition_id, scope, participant_id, custom_participant_id, allowed_at) VALUES (gen_uuid_v7(), :event, :scope, :person, :identity, '2026-10-14 12:00:00')",
                ['event' => self::COMPETITION, 'scope' => $this->day()->scope, 'person' => $participantId, 'identity' => 'p:' . $participantId],
            );
        }

        $this->choose(LoungeOpens::FirstStart);
        self::assertSame([self::OLIVIA, self::NORA], $this->voices(), 'what it was without a choice');
        $this->choose(LoungeOpens::Finished);
        self::assertSame([self::OLIVIA], $this->voices());
        $this->choose(LoungeOpens::Nobody);
        self::assertSame([], $this->voices());
    }

    /**
     * @return iterable<string, array{bool, null|LoungeOpens, null|LoungeOpens}>
     */
    public static function eventsTurningOnlineTimingOn(): iterable
    {
        yield 'a new one: its first online round' => [false, null, LoungeOpens::Finished];
        yield 'an existing one that never chose: as it was' => [true, null, null];
        yield 'its first one, chosen before' => [false, LoungeOpens::Nobody, LoungeOpens::Nobody];
    }

    #[DataProvider('eventsTurningOnlineTimingOn')]
    public function testANewOnlineEventStartsWithWhoeverHasFinished(bool $hasOnlineRound, null|LoungeOpens $chosen, null|LoungeOpens $expected): void
    {
        $this->connection->executeStatement('DELETE FROM online_round WHERE round_id = :second' . ($hasOnlineRound ? '' : ' OR round_id IN (SELECT id FROM competition_round WHERE competition_id = :event)'), ['second' => self::SECOND] + ($hasOnlineRound ? [] : ['event' => self::COMPETITION]));
        $this->connection->executeStatement('UPDATE competition SET online_lounge_opens = :opens WHERE id = :id', ['opens' => $chosen?->value, 'id' => self::COMPETITION]);
        $this->connection->executeStatement('DELETE FROM online_stage_settings WHERE competition_id = :id', ['id' => self::COMPETITION]);
        $this->entityManager->clear();

        $this->bus->dispatch(new EnableOnlineRound(self::COMPETITION, self::SECOND, PlayerFixture::PLAYER_ADMIN));

        self::assertSame($expected?->value, $this->connection->fetchOne('SELECT online_lounge_opens FROM competition WHERE id = :id', ['id' => self::COMPETITION]) ?: null);
        $this->written();
        self::assertSame($expected ?? LoungeOpens::FirstStart, $this->day()->opens, 'the rule its lounge goes by');
        // "Screen share on the stage" is on for a new one; an existing one keeps it off
        self::assertSame($hasOnlineRound ? [] : [true], $this->connection->fetchFirstColumn('SELECT stage_screen_share FROM online_stage_settings WHERE competition_id = :id', ['id' => self::COMPETITION]));
    }

    /**
     * Without a cache in between: the rule itself is asked
     *
     * @return list<null|string> of Olivia, Arthur and Nora
     */
    private function refusals(): array
    {
        return [$this->refusalOf(self::OLIVIA, self::ROUND), $this->refusalOf(self::ARTHUR, self::ROUND), $this->refusalOf(self::NORA, null)];
    }

    private function refusalOf(string $participantId, null|string $roundId): null|string
    {
        $participant = $this->entityManager->find(CompetitionParticipant::class, $participantId);
        self::assertNotNull($participant);
        $round = $roundId === null ? null : $this->entityManager->find(CompetitionRound::class, $roundId);

        return $this->access()->refusalOf($this->day(), $participant, $round, $round !== null, fresh: true);
    }

    /**
     * @return list<string>
     */
    private function notFinished(): array
    {
        return array_map(strval(...), array_keys($this->access()->notFinishedAmong($this->day(), [self::OLIVIA, self::ARTHUR, self::NORA], fresh: true)));
    }

    private function nextChangeAt(): null|int
    {
        return $this->access()->nextChangeAt($this->day());
    }

    private function venueIsOpen(): bool
    {
        return self::getContainer()->get(LoungeVenue::class)->compute($this->day())['open'];
    }

    /**
     * @return list<string>
     */
    private function voices(): array
    {
        /** @var list<string> $voices */
        $voices = $this->connection->fetchFirstColumn('SELECT participant_id FROM live_video_voice WHERE competition_id = :event ORDER BY participant_id', ['event' => self::COMPETITION]);

        return $voices;
    }

    private function access(): LoungeAccess
    {
        return self::getContainer()->get(LoungeAccess::class);
    }

    private function day(): LoungeDay
    {
        $round = $this->entityManager->find(CompetitionRound::class, self::ROUND);
        self::assertNotNull($round);
        $day = self::getContainer()->get(LoungeDays::class)->ofScope(self::COMPETITION, LiveVideoScope::hall($round)->value);
        self::assertNotNull($day);

        return $day;
    }

    private function choose(LoungeOpens $opens): void
    {
        $this->bus->dispatch(new ChangeLoungeOpens(self::COMPETITION, $opens));
        $this->written();
        self::assertSame($opens, $this->entityManager->find(Competition::class, self::COMPETITION)?->onlineLoungeOpens);
    }

    private function clockOf(string $roundId, null|string $status, null|string $startedAt = null, null|string $stoppedAt = null): void
    {
        $this->connection->executeStatement(
            'UPDATE competition_round SET stopwatch_status = :status, stopwatch_started_at = :started, stopwatch_stopped_at = :stopped WHERE id = :id',
            ['status' => $status, 'started' => $startedAt === null ? null : '2026-10-14 ' . $startedAt . ':00', 'stopped' => $stoppedAt === null ? null : '2026-10-14 ' . $stoppedAt . ':00', 'id' => $roundId],
        );
        $this->written();
    }

    private function later(string $by): void
    {
        self::assertInstanceOf(MockClock::class, $this->clock);
        $this->clock->modify($by);
    }

    private function resultOf(string $participantId, null|int $seconds): void
    {
        $this->connection->executeStatement('UPDATE competition_participant_round SET result_seconds = :seconds WHERE participant_id = :person AND round_id = :round', ['seconds' => $seconds, 'person' => $participantId, 'round' => self::ROUND]);
        $this->written();
    }

    /**
     * Written past the application: the next read is another request's, and cache.app outlives the test before
     */
    private function written(): void
    {
        $this->entityManager->clear();
        self::getContainer()->get(OnlineBoard::class)->forget(self::ROUND);
        self::getContainer()->get(OnlineBoard::class)->forget(self::SECOND);
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::COMPETITION);
    }

    private function ms(string $time): int
    {
        return RoundClock::milliseconds(new DateTimeImmutable('2026-10-14 ' . $time . ':00'));
    }
}
