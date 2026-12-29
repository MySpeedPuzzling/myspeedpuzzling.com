<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Symfony\Component\Mercure\Update;
use SpeedPuzzling\Web\Services\OfficialResultsSubscription;
use SpeedPuzzling\Web\Services\Lounge\LoungeSolvingAgain;
use SpeedPuzzling\Web\Services\Lounge\LoungeWall;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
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
use SpeedPuzzling\Web\Message\AllowLiveVideoVoice;
use SpeedPuzzling\Web\Message\AnswerOnlineMessageReport;
use SpeedPuzzling\Web\Message\AskToSpeak;
use SpeedPuzzling\Web\Exceptions\OnlineMessageNotFound;
use SpeedPuzzling\Web\Message\ChangeOnlineLounge;
use SpeedPuzzling\Web\MessageHandler\ReportOnlineMessageHandler;
use SpeedPuzzling\Web\Message\DeleteOnlineMessage;
use SpeedPuzzling\Web\Message\EscalateOnlineMessageReports;
use SpeedPuzzling\Web\Message\PruneOnlineMessages;
use SpeedPuzzling\Web\Message\ReportOnlineMessage;
use SpeedPuzzling\Web\Message\SendLoungeMessage;
use SpeedPuzzling\Web\Message\StopLiveVideoVoice;
use SpeedPuzzling\Web\Message\StopSpeaking;
use SpeedPuzzling\Web\Message\TakePersonOutOfVenue;
use SpeedPuzzling\Web\Query\GetLoungeMessages;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\LoungeVoiceAnswer;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\Lounge\LoungeVoices;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\OnlineMessageReportAnswer;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The lounge of an online event day (docs/features/online-competitions/venue-parts.md §4): the server decides who may
 * be heard (12 microphones, then hands in the order raised, Hands only), who gets in (closed, still solving, taken out -
 * by person, across their rows), the chat's limits (500 characters, the pace, closed) and its retention, reports and
 * their escalation, and the hosts' moderation log.
 *
 * The fixture's round is moved to "started half an hour ago" (TestClock: 2026-10-14 12:00 UTC), its clock not running
 * unless a test starts it - so the lounge is open and nobody is still solving.
 */
final class LoungeHandlersTest extends KernelTestCase
{
    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string NORA = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;
    private const string HOST = PlayerFixture::PLAYER_ADMIN;

    private MessageBusInterface $bus;
    private Connection $connection;
    private EntityManagerInterface $entityManager;
    private string $scope;
    private ClockInterface $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->bus = self::getContainer()->get(MessageBusInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->clock = self::getContainer()->get(ClockInterface::class);

        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id",
            ['id' => self::ROUND],
        );
        $this->entityManager->clear();
        // Written past the application, and cache.app (a file pool per worker) outlives the test before: its board or people
        // of this event - say Olivia's Done there, rolled back since - would still be found for a second or two (the frozen
        // clock never makes them old), and a countdown would let her in
        self::getContainer()->get(OnlineBoard::class)->forget(self::ROUND);
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::COMPETITION);

        $day = self::getContainer()->get(LoungeDays::class)->ofScope(self::COMPETITION, $this->hallScope());
        self::assertNotNull($day, 'the fixture round makes a lounge day');
        $this->scope = $day->scope;
    }

    /**
     * The board moved for somebody (a Done that stands, an undo): every page of the day hears `online.venue`, so a
     * finisher's lounge opens without a reload - not only when a microphone closed.
     */
    public function testABoardMoveTellsTheDaysPagesToReadTheLoungeAgain(): void
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);
        $access = self::getContainer()->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);
        $hub->reset();

        // Olivia is not solving (the clock does not run): her Done stands - nobody had a microphone to lose
        self::getContainer()->get(LoungeSolvingAgain::class)->check($access);

        $venue = array_filter($hub->getPublishedUpdates(), static fn (Update $update): bool => str_contains($update->getData(), '"online.venue"'));
        self::assertCount(1, $venue, 'the day\'s pages are told');
        self::assertSame([[OfficialResultsSubscription::stopwatchTopic(self::ROUND)]], array_values(array_map(static fn (Update $update): array => $update->getTopics(), $venue)));
    }

    public function testTwelveMicrophonesOpenAndTheRestRaiseHandsInTheOrderTheyAsked(): void
    {
        $people = $this->people(20);
        $answers = [];

        foreach ($people as $index => $participantId) {
            $this->advance('+1 second');
            $answers[$index] = $this->ask($participantId);
        }

        foreach (array_slice($answers, 0, LoungeVoices::MAX_OPEN) as $index => $answer) {
            self::assertSame(LoungeVoiceAnswer::OPEN, $answer->status, 'microphone ' . ($index + 1) . ' opens at once');
        }

        foreach (array_slice($answers, LoungeVoices::MAX_OPEN) as $index => $answer) {
            self::assertSame(LoungeVoiceAnswer::HAND, $answer->status, 'the 13th and later raise a hand');
            self::assertSame($index + 1, $answer->position, 'their place in line follows the order they asked');
        }

        self::assertSame(12, $this->rows('live_video_voice'));
        self::assertSame(8, $this->rows('online_raised_hand'));

        // Who may be heard is the server's list: the hosts plus the 12 open microphones
        $heard = self::getContainer()->get(LiveVideoVoices::class)->of(LiveVideoScope::fromValue($this->scope));
        self::assertCount(13, $heard);
        self::assertContains('h:*', $heard);
        self::assertContains('p:' . $people[0], $heard);
        self::assertNotContains('p:' . $people[12], $heard, 'a raised hand is not heard');

        // Asking again changes nothing: an open microphone stays, a hand keeps its place
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask($people[0])->status);
        self::assertSame(2, $this->ask($people[13])->position);

        // One stops speaking: the next one asking gets the free microphone (hosts let the line in by hand)
        $this->dispatch(new StopSpeaking(self::COMPETITION, $this->scope, $people[0]));
        self::assertSame(11, $this->rows('live_video_voice'));
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask($people[12])->status);
        self::assertSame(7, $this->rows('online_raised_hand'), 'the hand of who got the microphone is lowered');

        // A host lets somebody in beyond twelve; their hand is lowered, it is logged
        $this->dispatch(new AllowLiveVideoVoice(self::COMPETITION, $this->scope, 'p:' . $people[19], self::HOST, $people[19]));
        self::assertSame(13, $this->rows('live_video_voice'));
        self::assertSame(6, $this->rows('online_raised_hand'));
        self::assertSame(['let_speak'], $this->logged());

        // A host mutes one: off the list, logged
        $this->dispatch(new StopLiveVideoVoice($this->scope, 'p:' . $people[19], self::COMPETITION, self::HOST, $people[19]));
        self::assertNotContains('p:' . $people[19], self::getContainer()->get(LiveVideoVoices::class)->of(LiveVideoScope::fromValue($this->scope)));
        self::assertSame(['let_speak', 'mute'], $this->logged());
    }

    public function testHandsOnlyMakesEverybodyRaiseAHandAndMuteEveryoneEmptiesTheMicrophones(): void
    {
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask(self::NORA)->status);

        $this->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->scope, OnlineModerationActionType::HandsOnly, self::HOST));
        $answer = $this->ask(self::ARTHUR);
        self::assertSame(LoungeVoiceAnswer::HAND, $answer->status, 'Hands only: nobody opens their own microphone');
        self::assertSame(1, $answer->position);

        $this->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->scope, OnlineModerationActionType::MuteEveryone, self::HOST));
        self::assertSame(0, $this->rows('live_video_voice'));
        self::assertSame(['hands_only', 'mute_everyone'], $this->logged());
    }

    public function testWhoGetsIn(): void
    {
        // Entered in the running round without a standing finish: still solving - no chat, no voice
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => self::ROUND],
        );
        $this->entityManager->clear();

        $this->assertRefused('still_solving', fn () => $this->ask(self::OLIVIA));
        $this->assertRefused('still_solving', fn () => $this->say(self::OLIVIA, 'Hello'));
        // Somebody of the event who is not in the running round gets in
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask(self::NORA)->status);

        // The round's clock stops: everybody of the round is in
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_stopped_at = '2026-10-14 11:55:00' WHERE id = :id",
            ['id' => self::ROUND],
        );
        $this->entityManager->clear();
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask(self::OLIVIA)->status);

        // A host closes the lounge: every voice goes, nobody gets in; reopened, they do again
        $this->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->scope, OnlineModerationActionType::CloseLounge, self::HOST));
        self::assertSame(0, $this->rows('live_video_voice'));
        $this->assertRefused('closed', fn () => $this->ask(self::ARTHUR));
        $this->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->scope, OnlineModerationActionType::ReopenLounge, self::HOST));
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask(self::ARTHUR)->status);

        // Reopened by a host, it stays open until 6 h after the day's last round ended (stopped at 11:55), then closes
        $this->advance('+5 hours 50 minutes');
        self::assertTrue($this->say(self::NORA, 'Still here'));
        $this->advance('+10 minutes');
        $this->assertRefused('closed', fn () => $this->say(self::NORA, 'Still here?'));

        // Without a video identity the page is not in the room yet
        $this->advance('-6 hours');
        $this->assertRefused('not_in_room', fn () => $this->ask(self::NORA, identity: null));
    }

    /**
     * The extra time after the limit (docs/features/online-competitions/extra-time.md): who keeps going in it is still
     * solving - its end, not the limit, lets them in. The fixture round has a 60-minute limit.
     */
    public function testWhoKeepsGoingInTheExtraTimeIsStillSolving(): void
    {
        $this->connection->executeStatement('UPDATE online_round SET extra_minutes = 10 WHERE round_id = :id', ['id' => self::ROUND]);
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = :at WHERE id = :id",
            ['at' => $this->clock->now()->modify('-65 minutes')->format('Y-m-d H:i:s'), 'id' => self::ROUND],
        );
        $this->entityManager->clear();

        $this->assertRefused('still_solving', fn () => $this->ask(self::OLIVIA));
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask(self::NORA)->status);
        $day = self::getContainer()->get(LoungeDays::class)->ofScope(self::COMPETITION, $this->scope);
        self::assertNotNull($day);
        $loungeAccess = self::getContainer()->get(LoungeAccess::class);
        self::assertSame([strtolower(self::ROUND)], $loungeAccess->solvingRoundsOf($day));
        self::assertSame(
            RoundClock::milliseconds($this->clock->now()->modify('+5 minutes')),
            $loungeAccess->nextChangeAt($day),
            'the end of the extra time is the next change',
        );

        // The extra time is over: everybody of the round is in
        $this->advance('+6 minutes');
        $this->entityManager->clear();
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask(self::OLIVIA)->status);
    }

    /**
     * Finished in the extra time, a microphone, then "Keep puzzling": solving again after the limit takes the microphone
     * away as before it - the check reads the round's clock with its extra time
     */
    public function testGoingBackToSolvingInTheExtraTimeTakesTheMicrophoneAway(): void
    {
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask(self::OLIVIA)->status);
        $this->connection->executeStatement('UPDATE online_round SET extra_minutes = 10 WHERE round_id = :id', ['id' => self::ROUND]);
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = :at WHERE id = :id",
            ['at' => $this->clock->now()->modify('-65 minutes')->format('Y-m-d H:i:s'), 'id' => self::ROUND],
        );
        $this->entityManager->clear();
        $access = self::getContainer()->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);
        self::assertTrue($access->clock?->isInExtraTime(), 'five minutes into the extra time');

        self::getContainer()->get(LoungeSolvingAgain::class)->check($access);

        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM live_video_voice WHERE participant_id = :id', ['id' => self::OLIVIA]));

        // The stage's wall of puzzle cameras keeps who is still puzzling in the extra time
        $this->connection->executeStatement('UPDATE online_round SET video_enabled = true, participants_see_each_other = true WHERE round_id = :id', ['id' => self::ROUND]);
        $this->entityManager->clear();
        $round = $this->entityManager->find(CompetitionRound::class, self::ROUND) ?? self::fail('no round');
        $settings = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        self::assertContains(strtolower(self::OLIVIA), array_column(self::getContainer()->get(LoungeWall::class)->forHosts($round, $settings), 'id'));
    }

    /**
     * A microphone opened while waiting for a round: from a minute before its start until their Done nobody hears it - no
     * phone, no host - and it holds no place
     */
    public function testAMicrophoneStillOpenWhenItsRoundStartsIsHeardByNobody(): void
    {
        // A round of the morning: the lounge is open before this one starts
        $round = $this->entityManager->find(CompetitionRound::class, self::ROUND) ?? self::fail('no round');
        $morning = new CompetitionRound(id: Uuid::uuid7(), competition: $round->competition, name: 'Morning', minutesLimit: 60, startsAt: $round->startsAt->modify('-2 hours'));
        $morning->startStopwatch($morning->startsAt);
        $this->entityManager->persist($morning);
        $this->entityManager->persist(new OnlineRound(Uuid::uuid7(), $morning, $round->startsAt->modify('-7 days'), null));
        $this->entityManager->flush();
        $people = $this->people(LoungeVoices::MAX_OPEN - 2);
        array_walk($people, fn (string $participantId) => $this->ask($participantId));
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask(self::OLIVIA)->status);
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask(self::NORA)->status);
        self::assertSame([true, true, true, true], [...$this->heard(self::OLIVIA), ...$this->heard(self::NORA)]);

        foreach (['in an hour' => ['scheduled', '13:00:00', true], 'the countdown' => ['scheduled', '12:00:40', false], 'GO' => ['running', '12:00:00', false]] as $moment => [$status, $startsAt, $isHeard]) {
            $this->connection->executeStatement(
                'UPDATE competition_round SET stopwatch_status = :status, stopwatch_started_at = :at WHERE id = :id',
                ['id' => self::ROUND, 'status' => $status, 'at' => '2026-10-14 ' . $startsAt],
            );
            $this->entityManager->clear();
            self::assertSame([$isHeard, $isHeard], $this->heard(self::OLIVIA), $moment);
            self::assertSame([true, true], $this->heard(self::NORA), $moment . ': she does not solve this round');

            if ($isHeard === false) {
                $this->assertRefused('still_solving', fn () => $this->ask(self::OLIVIA), $moment);
            }
        }

        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask($this->participant('Late Guest'))->status, 'her place is free');
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM live_video_voice WHERE participant_id = :id', ['id' => self::OLIVIA]));
    }

    /**
     * A round without a time limit planned for 8:00 and started at 11:30: the lounge counts from its real start, stays
     * open while it runs (also past the planned end + 2 h) and closes 2 h after its clock is stopped
     */
    public function testARoundStartedLateWithoutATimeLimitKeepsTheLoungeOpenWhileItRuns(): void
    {
        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 08:00:00', minutes_limit = NULL, stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => self::ROUND],
        );
        $this->entityManager->clear();

        self::assertTrue($this->say(self::NORA, 'Open at noon'));
        $this->advance('+3 hours');
        self::assertTrue($this->say(self::NORA, 'Still running at 15:00 - open'));

        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_stopped_at = '2026-10-14 15:30:00' WHERE id = :id",
            ['id' => self::ROUND],
        );
        $this->entityManager->clear();
        $this->advance('+2 hours 20 minutes');
        self::assertTrue($this->say(self::NORA, '17:20 - open until 17:30'));
        $this->advance('+20 minutes');
        $this->assertRefused('closed', fn () => $this->say(self::NORA, '17:40 - closed'));
    }

    public function testABanForTheRestOfTheEventTakesThePersonOutOfEveryRowOfTheirs(): void
    {
        // Olivia (a signed-in player) has a second row in the event - the same person
        $second = $this->participant('Olivia Again', PlayerFixture::PLAYER_REGULAR);
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask(self::OLIVIA)->status);
        self::assertSame(LoungeVoiceAnswer::HAND, $this->ask($second, handOnly: true)->status);

        $ids = $this->dispatch(new TakePersonOutOfVenue(self::COMPETITION, $this->scope, self::OLIVIA, true, self::HOST, Uuid::uuid7()->toString()));

        self::assertIsArray($ids);
        self::assertEqualsCanonicalizing([self::OLIVIA, $second], $ids, 'both rows of the person, for the rooms to drop');
        self::assertSame(0, $this->rows('live_video_voice'));
        self::assertSame(0, $this->rows('online_raised_hand'));
        self::assertSame(1, $this->rows('live_video_ban'));

        $this->assertRefused('taken_out', fn () => $this->ask(self::OLIVIA));
        $this->assertRefused('taken_out', fn () => $this->ask($second), 'the other row of the same player is out too');
        $this->assertRefused('taken_out', fn () => $this->say($second, 'Let me back in'));
        // Somebody else is not
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask(self::ARTHUR)->status);
        self::assertSame(['ban'], $this->logged());

        // "Only take out": voices go, nothing is stored against them
        $this->dispatch(new TakePersonOutOfVenue(self::COMPETITION, $this->scope, self::ARTHUR, false, self::HOST, Uuid::uuid7()->toString()));
        self::assertSame(0, $this->rows('live_video_voice'));
        self::assertSame(1, $this->rows('live_video_ban'));
        self::assertSame(LoungeVoiceAnswer::OPEN, $this->ask(self::ARTHUR)->status, 'taken out only now: may come back');
    }

    public function testTheChatsTextLimitsAndPace(): void
    {
        $id = Uuid::uuid7()->toString();
        self::assertTrue($this->say(self::NORA, '  ' . str_repeat('ž', 500) . "\n", $id));
        self::assertSame(str_repeat('ž', 500), $this->connection->fetchOne('SELECT text FROM online_message WHERE id = :id', ['id' => $id]));
        // A resend of the same line is the same line
        self::assertFalse($this->say(self::NORA, 'whatever', $id));
        // Another person's line with that id is refused
        $this->assertRefused('taken', fn () => $this->say(self::ARTHUR, 'mine', $id));

        $this->assertRefused('too_long', fn () => $this->say(self::ARTHUR, str_repeat('a', 501)));
        $this->assertRefused('empty', fn () => $this->say(self::ARTHUR, " \n "));

        // Open chat: one line per 2 seconds per person
        $this->assertRefused('too_soon', fn () => $this->say(self::NORA, 'again'));
        $this->advance('+2 seconds');
        self::assertTrue($this->say(self::NORA, 'again'));

        // Slow: one per 30 s
        $this->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->scope, OnlineModerationActionType::ChatSlow, self::HOST));
        $this->advance('+10 seconds');
        $this->assertRefused('too_soon', fn () => $this->say(self::NORA, 'slow'));
        $this->advance('+20 seconds');
        self::assertTrue($this->say(self::NORA, 'slow'));

        // Closed: only the hosts write
        $this->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->scope, OnlineModerationActionType::ChatClosed, self::HOST));
        $this->advance('+1 minute');
        $this->assertRefused('chat_closed', fn () => $this->say(self::NORA, 'closed?'));
        self::assertTrue($this->dispatch(new SendLoungeMessage(Uuid::uuid7()->toString(), self::COMPETITION, $this->scope, self::ROUND, null, self::HOST, 'From the host')));

        // Every line has its number in the lounge, in order
        $seqs = $this->connection->fetchFirstColumn("SELECT scope_seq FROM online_message WHERE channel = 'lounge' ORDER BY scope_seq");
        self::assertSame([1, 2, 3, 4], array_map(static fn (mixed $seq): int => is_numeric($seq) ? (int) $seq : -1, $seqs));
    }

    public function testTheChatLeavesOutWhomTheViewerBlockedAndDeletedLines(): void
    {
        // A writer whose player PLAYER_REGULAR (Olivia's) blocked
        $blockedWriter = $this->participant('Blocked Writer', PlayerFixture::PLAYER_PRIVATE);
        $hidden = Uuid::uuid7()->toString();
        $kept = Uuid::uuid7()->toString();
        $this->say($blockedWriter, 'Do not show me', $hidden);
        $this->say(self::NORA, 'Hi everybody', $kept);

        $read = self::getContainer()->get(GetLoungeMessages::class);
        $forOlivia = $read->forViewer($this->scope, [PlayerFixture::PLAYER_PRIVATE], null);
        self::assertSame([$kept], array_column($forOlivia['messages'], 'id'));
        self::assertStringNotContainsString('Do not show me', json_encode($forOlivia, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($blockedWriter, json_encode($forOlivia, JSON_THROW_ON_ERROR));

        $forOthers = $read->forViewer($this->scope, [], null);
        self::assertSame([$hidden, $kept], array_column($forOthers['messages'], 'id'));
        self::assertSame(['id', 'from', 'host', 'account', 'text', 'atMs', 'seq'], array_keys($forOthers['messages'][0]), 'no name, no player - names come from people');

        // The writer deletes their own line: gone for everybody, listed as deleted for pages that have it
        $this->dispatch(new DeleteOnlineMessage(self::COMPETITION, $kept, self::NORA, null));
        $after = $read->forViewer($this->scope, [], 2);
        self::assertSame([], $after['messages']);
        self::assertContains($kept, $after['deleted']);
        // Somebody else may not delete it
        $this->assertRefused('taken', fn () => $this->dispatch(new DeleteOnlineMessage(self::COMPETITION, $hidden, self::ARTHUR, null)));
    }

    public function testAReportReachesTheHostsAndASignedInReportersIsEscalatedAtOnce(): void
    {
        $line = Uuid::uuid7()->toString();
        $this->say(self::ARTHUR, 'Something rude', $line);

        $this->assertRefused('own', fn () => $this->report($line, self::ARTHUR));

        // Olivia is signed in: the admins' content reports get it at once; a repeat answers "already reported"
        $this->report($line, self::OLIVIA, $answer);
        self::assertSame(ReportOnlineMessageHandler::REPORTED, $answer);
        $this->report($line, self::OLIVIA, $answer);
        self::assertSame(ReportOnlineMessageHandler::ALREADY, $answer);
        self::assertSame(1, $this->rows('online_message_report'), 'one report per person');
        self::assertEquals(1, $this->connection->fetchOne("SELECT COUNT(*) FROM content_report WHERE subject_type = 'online_message' AND subject_id = :id", ['id' => $line]));

        // Nora is a guest: waits a day for the hosts, then goes to the admins too
        $reportId = $this->report($line, self::NORA);
        self::assertNull($this->connection->fetchOne('SELECT escalated_at FROM online_message_report WHERE id = :id', ['id' => $reportId]));
        $this->advance('+25 hours');
        $this->dispatch(new EscalateOnlineMessageReports());
        self::assertNotNull($this->connection->fetchOne('SELECT escalated_at FROM online_message_report WHERE id = :id', ['id' => $reportId]));

        // A host answers "Delete": the line is gone, the report answered, logged
        $this->dispatch(new AnswerOnlineMessageReport(self::COMPETITION, $reportId, OnlineMessageReportAnswer::Deleted, self::HOST));
        self::assertNotNull($this->connection->fetchOne('SELECT deleted_at FROM online_message WHERE id = :id', ['id' => $line]));
        self::assertSame('deleted', $this->connection->fetchOne('SELECT answer FROM online_message_report WHERE id = :id', ['id' => $reportId]));
        self::assertSame(['delete_message'], $this->logged());
    }

    /**
     * A report is of a line the reporter can see, made while they may be in the lounge, and at most 20 a day - a report
     * reaches the admins, it must not be a way to flood them
     */
    public function testAReportOnlyOfAVisibleLineByWhomMayBeInAndAtMostTwentyADay(): void
    {
        // Deleted, or of another day of the event: as if not there
        $deleted = $this->line(1);
        $this->connection->executeStatement('UPDATE online_message SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $deleted]);
        $this->assertNotFound(fn () => $this->report($deleted, self::OLIVIA));
        $this->assertNotFound(fn () => $this->report($this->line(2, 'hall:' . self::COMPETITION . ':2026-10-13'), self::OLIVIA));

        // Still solving: no report either (she cannot read the lounge)
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => self::ROUND],
        );
        $this->entityManager->clear();
        $this->assertRefused('still_solving', fn () => $this->report($this->line(3), self::OLIVIA));
        $this->connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_stopped_at = '2026-10-14 11:55:00' WHERE id = :id", ['id' => self::ROUND]);
        $this->entityManager->clear();

        // 20 a day, a guest too
        foreach ([self::OLIVIA, self::NORA] as $reporter) {
            for ($i = 0; $i < ReportOnlineMessageHandler::MAX_PER_DAY; $i++) {
                $this->report($this->line(10 + $i + ($reporter === self::NORA ? 100 : 0)), $reporter);
            }

            $this->assertRefused('too_many', fn () => $this->report($this->line(300 + ($reporter === self::NORA ? 1 : 0)), $reporter), $reporter);
        }

        self::assertSame(2 * ReportOnlineMessageHandler::MAX_PER_DAY, $this->rows('online_message_report'));
    }

    private function assertNotFound(callable $action): void
    {
        try {
            $action();
            self::fail('Expected the message not to be found');
        } catch (OnlineMessageNotFound) {
            // The bus lets a not-found through unwrapped (an HTTP 404 exception)
            self::addToAssertionCount(1);
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf(OnlineMessageNotFound::class, $exception->getPrevious());
        } finally {
            $this->entityManager->clear();
        }
    }

    public function testTheChatTheReportsAndTheLogArePrunedAfterThirtyDays(): void
    {
        $line = Uuid::uuid7()->toString();
        $this->say(self::ARTHUR, 'Old line', $line);
        $this->report($line, self::NORA);
        $this->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->scope, OnlineModerationActionType::ChatSlow, self::HOST));

        $this->advance('+29 days');
        $this->dispatch(new PruneOnlineMessages());
        self::assertSame(1, $this->rows('online_message'));
        self::assertSame(1, $this->rows('online_moderation_action'));

        $this->advance('+2 days');
        $this->dispatch(new PruneOnlineMessages());
        self::assertSame(0, $this->rows('online_message'));
        self::assertSame(0, $this->rows('online_message_report'), 'its reports go with it');
        self::assertSame(0, $this->rows('online_moderation_action'));
    }

    /**
     * The test container's clock is a MockClock (config/services_test.php)
     */
    private function advance(string $modifier): void
    {
        self::assertInstanceOf(MockClock::class, $this->clock);
        $this->clock->modify($modifier);
    }

    /**
     * @return array{bool, bool} in the list of open microphones, in the list for the video
     */
    private function heard(string $participantId): array
    {
        $day = self::getContainer()->get(LoungeDays::class)->ofScope(self::COMPETITION, $this->scope);
        self::assertNotNull($day);
        $venue = self::getContainer()->get(LoungeVenue::class)->compute($day);

        return [in_array($participantId, $venue['voices'], true), in_array('p:' . $participantId, $venue['heard'], true)];
    }

    private function hallScope(): string
    {
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(self::ROUND);

        return LiveVideoScope::hall($round)->value;
    }

    private function ask(string $participantId, bool $handOnly = false, null|string $identity = 'default'): LoungeVoiceAnswer
    {
        $answer = $this->dispatch(new AskToSpeak(
            competitionId: self::COMPETITION,
            scope: $this->scope,
            roundId: self::ROUND,
            participantId: $participantId,
            identity: $identity === 'default' ? 'p:' . $participantId : $identity,
            presenceKey: $participantId,
            handOnly: $handOnly,
        ));
        self::assertInstanceOf(LoungeVoiceAnswer::class, $answer);

        return $answer;
    }

    private function say(string $participantId, string $text, null|string $id = null): bool
    {
        $result = $this->dispatch(new SendLoungeMessage($id ?? Uuid::uuid7()->toString(), self::COMPETITION, $this->scope, self::ROUND, $participantId, null, $text));
        self::assertIsBool($result);

        return $result;
    }

    /**
     * @param-out string $answer
     */
    private function report(string $messageId, string $reporter, null|string &$answer = null): string
    {
        $reportId = Uuid::uuid7()->toString();
        $result = $this->dispatch(new ReportOnlineMessage($reportId, self::COMPETITION, $messageId, $reporter, $this->scope, self::ROUND));
        self::assertIsString($result);
        $answer = $result;

        return $reportId;
    }

    /**
     * A lounge line of Arthur's written straight into the table (`scope` = another day when given)
     */
    private function line(int $seq, null|string $scope = null): string
    {
        $id = Uuid::uuid7()->toString();
        $this->connection->executeStatement(
            "INSERT INTO online_message (id, competition_id, round_id, channel, kind, participant_id, text, received_at, scope, scope_seq)
             VALUES (:id, :competition, :round, 'lounge', 'text', :participant, 'Line', " . TestClock::SQL_NOW . ', :scope, :seq)',
            ['id' => $id, 'competition' => self::COMPETITION, 'round' => self::ROUND, 'participant' => self::ARTHUR, 'scope' => $scope ?? $this->scope, 'seq' => 1000 + $seq],
        );

        return $id;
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

    /**
     * @return list<string>
     */
    private function people(int $count): array
    {
        $ids = [];

        for ($i = 1; $i <= $count; $i++) {
            $ids[] = $this->participant('Lounge Guest ' . $i);
        }

        return $ids;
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
