<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Stage;

use DateInterval;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\LiveVideoMember;
use SpeedPuzzling\Web\Message\RetryLiveVideoRemoval;
use SpeedPuzzling\Web\Message\ScheduleRoundStart;
use SpeedPuzzling\Web\Message\TidyStageMeeting;
use SpeedPuzzling\Web\MessageHandler\RetryLiveVideoRemovalHandler;
use SpeedPuzzling\Web\MessageHandler\TidyStageMeetingHandler;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\LiveVideoMemberRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\RoundStopwatchLiveUpdates;
use SpeedPuzzling\Web\Services\Stage\StageGuestActs;
use SpeedPuzzling\Web\Services\Stage\StageMeetingRemoval;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\OnlineStage\OnlineStageScene;
use SpeedPuzzling\Web\Tests\OnlineStage\StageWatchScene;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Whoever stops standing on the Stage is out of the day's public stage meeting, by the server (StageMeetingRemoval,
 * venue-parts.md §3 "As built: S") - a page that keeps publishing its puzzle camera there reaches no spectator: a host's
 * Thank you, the guest's Leave, their round's countdown (now, or at the moment a start further ahead makes them solving),
 * a host's mute. Only the stage meeting: the hall keeps them. Who stands stays in: their own microphone off keeps a guest
 * on the Stage, muted (StageGuests - the joined invitation, never the voice); "Mute everyone" and a closed lounge skip a
 * standing guest's voice (ChangeOnlineLoungeHandler::standingGuests()). The meeting's key is refused to anybody
 * not standing at that moment, also when standing ended while the key was made; a refused delete is tried again while
 * they do not stand (anybody while spectators are off).
 */
final class StageMeetingRemovalTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string HOST = PlayerFixture::PLAYER_ADMIN;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string NORA_TOKEN = 'NoraStageGuestTokenAb2';

    private KernelBrowser $browser;
    private Connection $connection;

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->connection = self::getContainer()->get(Connection::class);

        // Nora stands on the Stage beside the host on air, spectators allowed - and is in the public stage meeting
        StageWatchScene::open(self::getContainer(), self::HOST);
        OnlineStageScene::standGuest(self::getContainer(), self::HOST, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->connection->executeStatement('UPDATE competition_participant SET online_token = :token WHERE id = :id', ['token' => self::NORA_TOKEN, 'id' => OnlineStageScene::GUEST]);
        $this->askKey();
        self::assertResponseIsSuccessful('standing: the key of the stage meeting');
        self::assertSame(1, $this->stageMembers(), 'a member of the public stage meeting');
        RealtimeKitHttpMock::reset();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testWhoStillStandsStaysInTheMeeting(): void
    {
        self::assertSame([], self::getContainer()->get(StageMeetingRemoval::class)->tidy($this->round()));
        self::assertSame([], $this->deletes());
        self::assertSame(1, $this->stageMembers());
    }

    public function testAHostsThankYouTakesTheGuestOutOfTheStageMeetingOnly(): void
    {
        $day = self::getContainer()->get(LoungeDays::class)->ofRound($this->round());
        self::assertNotNull($day);
        $inviteId = $this->connection->fetchOne("SELECT id FROM studio_invite WHERE participant_id = :id AND place = 'stage'", ['id' => OnlineStageScene::GUEST]);
        self::assertIsString($inviteId);

        self::assertNull(self::getContainer()->get(StageGuestActs::class)->thank($day, $inviteId, self::HOST));

        $this->assertOutOfTheStageMeetingOnly();
        $this->assertKeyRefused();
    }

    public function testTheGuestsOwnLeaveTakesThemOut(): void
    {
        $this->browser->request('POST', '/api/compete/' . self::NORA_TOKEN . '/stage/answer', server: self::pageHeaders(), content: json_encode(['inviteId' => '', 'answer' => 'leave'], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        $this->assertOutOfTheStageMeetingOnly();
        $this->assertKeyRefused();
    }

    public function testTheirRoundsCountdownTakesThemOutAtOnce(): void
    {
        $this->scheduleStart(20);

        $this->assertOutOfTheStageMeetingOnly();
        $this->assertKeyRefused();
        self::assertSame([], $this->planned(), 'nothing to plan: solving already');
    }

    public function testAStartFurtherAheadIsTidiedAgainWhenItMakesThemSolving(): void
    {
        // Here the lounge opens only with this round's start, so standing ends at once; on a day whose lounge an earlier
        // round opened it ends only when the countdown makes them solving - with no request then: planned for that moment
        $this->scheduleStart(300);
        $planned = $this->planned();
        self::assertCount(1, $planned);
        self::assertSame(self::ROUND, $planned[0]['message']->roundId);
        self::assertSame(300_000 - LoungeAccess::SOLVING_BEFORE_START_MS + 1000, $planned[0]['delay'], 'a second after the countdown makes them solving');
    }

    public function testThePlannedTidyTakesOutWhoNoLongerStandsAtItsMoment(): void
    {
        // That moment: the start is less than a minute away - written as it is then, no request telling anybody
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'scheduled', stopwatch_started_at = :at WHERE id = :id",
            ['at' => TestClock::now()->add(new DateInterval('PT50S'))->format('Y-m-d H:i:s'), 'id' => self::ROUND],
        );
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        OnlineStageScene::forget(self::getContainer());

        $removed = self::getContainer()->get(TidyStageMeetingHandler::class)(new TidyStageMeeting(self::ROUND));

        self::assertSame([OnlineStageScene::GUEST], $removed);
        $this->assertOutOfTheStageMeetingOnly();
        self::assertSame([], self::getContainer()->get(TidyStageMeetingHandler::class)(new TidyStageMeeting('018d0050-0000-0000-0000-0000000fffff')), 'a round gone meanwhile: nothing');
    }

    public function testAHostsMuteTakesTheGuestOut(): void
    {
        TestingLogin::asPlayer($this->browser, self::HOST);
        $this->browser->request('POST', '/en/online-competitions/' . StageWatchScene::COMPETITION . '/moderation/act', [
            '_token' => 'csrf-token', 'act' => 'mute', 'day' => StageWatchScene::DAY, 'participant_id' => OnlineStageScene::GUEST,
        ]);
        self::assertResponseRedirects();

        $this->assertOutOfTheStageMeetingOnly();
        $this->assertKeyRefused();
    }

    public function testMuteEveryoneKeepsTheGuestOnTheStage(): void
    {
        TestingLogin::asPlayer($this->browser, self::HOST);
        $this->browser->request('POST', '/en/online-competitions/' . StageWatchScene::COMPETITION . '/moderation/act', [
            '_token' => 'csrf-token', 'act' => 'mute_everyone', 'day' => StageWatchScene::DAY,
        ]);
        self::assertResponseRedirects();

        $this->assertStillInTheStageMeeting();
    }

    public function testAMuteFromTheControlRoomTakesTheGuestOut(): void
    {
        TestingLogin::asPlayer($this->browser, self::HOST);
        $this->browser->request('POST', '/en/online-rounds/' . self::ROUND . '/live-video/voices', server: self::pageHeaders(), content: json_encode(['participantId' => OnlineStageScene::GUEST, 'allowed' => false], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        $this->assertOutOfTheStageMeetingOnly();
    }

    public function testTheGuestsOwnMicrophoneOffKeepsThemInTheMeeting(): void
    {
        // Muting to cough is no way off the Stage (2026-12-24): only Leave, a Thank you, a host's mute, a ban, their round
        $this->browser->request('POST', '/api/compete/' . self::NORA_TOKEN . '/lounge/voice', server: self::pageHeaders(), content: json_encode(['action' => 'stop'], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();

        $this->assertStillInTheStageMeeting();
        $this->askKey();
        self::assertResponseIsSuccessful('muted, still standing: the key of the stage meeting');
    }

    public function testClosingTheLoungeKeepsTheGuestOnTheStage(): void
    {
        TestingLogin::asPlayer($this->browser, self::HOST);
        $this->browser->request('POST', '/en/online-competitions/' . StageWatchScene::COMPETITION . '/moderation/act', [
            '_token' => 'csrf-token', 'act' => 'close_lounge', 'day' => StageWatchScene::DAY,
        ]);
        self::assertResponseRedirects();

        $this->assertStillInTheStageMeeting();
    }

    public function testARefusedDeleteIsTriedAgainWhileTheyDoNotStand(): void
    {
        $member = $this->stageMemberId();
        self::assertFalse(self::getContainer()->get(StageMeetingRemoval::class)->staysOut($this->member($member)), 'standing: kept');

        $this->standingEndsWithoutAnyRequest();
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer([], 500));
        self::getContainer()->get(StageMeetingRemoval::class)->tidy($this->round());
        self::assertSame(1, $this->stageMembers(), 'RealtimeKit refused: still there');
        self::assertContains($member, $this->retries(), 'tried again from the queue');

        RealtimeKitHttpMock::reset();
        self::getContainer()->get(RetryLiveVideoRemovalHandler::class)(new RetryLiveVideoRemoval($member));
        $this->assertOutOfTheStageMeetingOnly();
    }

    public function testWhileSpectatorsAreOffEveryMemberStaysOutHostsToo(): void
    {
        $this->askHostKey();
        $members = $this->connection->fetchAllAssociative(
            'SELECT m.id, m.participant_id FROM live_video_member m JOIN live_video_room r ON r.id = m.room_id WHERE r.scope = :scope',
            ['scope' => StageWatchScene::STAGE_ROOM],
        );
        self::assertCount(2, $members, 'the host and the guest');
        $removal = self::getContainer()->get(StageMeetingRemoval::class);

        foreach ($members as $row) {
            self::assertIsString($row['id']);
            self::assertFalse($removal->staysOut($this->member($row['id'])), 'spectators on, the guest standing');
        }

        StageWatchScene::allow(self::getContainer(), false);

        foreach ($members as $row) {
            self::assertIsString($row['id']);
            self::assertTrue($removal->staysOut($this->member($row['id'])), 'spectators off: tried again until out');
        }
    }

    public function testAKeyMadeAsAHostEndedTheInvitationIsDeletedAgainAndRefused(): void
    {
        // Another request ends the standing while RealtimeKit makes the key: the controller's check passed long before,
        // this request's entities stay as they were loaded
        $this->whileTheKeyIsMade(fn () => $this->endTheInvitation());
    }

    public function testAKeyMadeAsTheirRoundsCountdownBeganIsDeletedAgainAndRefused(): void
    {
        $this->whileTheKeyIsMade(fn () => $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'scheduled', stopwatch_started_at = :at WHERE id = :id",
            ['at' => TestClock::now()->add(new DateInterval('PT20S'))->format('Y-m-d H:i:s'), 'id' => self::ROUND],
        ));
    }

    /**
     * @param \Closure(): mixed $standingEnds raw SQL only - nothing of this request is cleared or forgotten
     */
    private function whileTheKeyIsMade(\Closure $standingEnds): void
    {
        $ended = false;
        RealtimeKitHttpMock::during('/token', static function () use ($standingEnds, &$ended): void {
            $standingEnds();
            $ended = true;
        });

        $this->askKey();

        self::assertTrue($ended, 'standing ended while the key was made');
        self::assertResponseStatusCodeSame(409);
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($answer);
        self::assertSame('not_standing', $answer['error'] ?? null);
        $this->assertOutOfTheStageMeetingOnly();
    }

    /**
     * Standing ends with no request of ours: their invitation is over (as a Thank you leaves it)
     */
    private function standingEndsWithoutAnyRequest(): void
    {
        $this->endTheInvitation();
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        OnlineStageScene::forget(self::getContainer());
    }

    private function endTheInvitation(): int|string
    {
        return $this->connection->executeStatement(
            "UPDATE studio_invite SET status = 'ended' WHERE participant_id = :id AND place = 'stage' AND status = 'joined'",
            ['id' => OnlineStageScene::GUEST],
        );
    }

    private function assertStillInTheStageMeeting(): void
    {
        self::assertSame([], $this->deletes(), 'nobody deleted');
        self::assertSame(1, $this->stageMembers(), 'still a member of the public stage meeting');
        self::assertSame([], self::getContainer()->get(StageMeetingRemoval::class)->tidy($this->round()), 'standing: tidy leaves them in');
    }

    private function askHostKey(): void
    {
        TestingLogin::asPlayer($this->browser, self::HOST);
        $this->browser->request('POST', '/online-stage/' . StageWatchScene::COMPETITION . '/public-key', server: self::pageHeaders(), content: json_encode(['day' => StageWatchScene::DAY], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        RealtimeKitHttpMock::reset();
    }

    private function stageMemberId(): string
    {
        $id = $this->connection->fetchOne(
            'SELECT m.id FROM live_video_member m JOIN live_video_room r ON r.id = m.room_id WHERE r.scope = :scope AND m.participant_id = :id',
            ['scope' => StageWatchScene::STAGE_ROOM, 'id' => OnlineStageScene::GUEST],
        );
        self::assertIsString($id);

        return $id;
    }

    private function member(string $id): LiveVideoMember
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $member = self::getContainer()->get(LiveVideoMemberRepository::class)->find($id);
        self::assertNotNull($member);

        return $member;
    }

    /**
     * @return list<string> the member ids queued to be tried again
     */
    private function retries(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $ids = [];

        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof RetryLiveVideoRemoval) {
                $ids[] = $message->memberId;
            }
        }

        return $ids;
    }

    private function scheduleStart(int $inSeconds): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new ScheduleRoundStart(self::ROUND, TestClock::now()->add(new DateInterval('PT' . $inSeconds . 'S')), self::HOST));
        // As AbstractRoundStopwatchController and API v1 do after the commit
        self::getContainer()->get(RoundStopwatchLiveUpdates::class)->stopwatchChanged(self::ROUND);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        OnlineStageScene::forget(self::getContainer());
    }

    private function assertOutOfTheStageMeetingOnly(): void
    {
        $stageMeeting = $this->connection->fetchOne('SELECT provider_meeting_id FROM live_video_room WHERE scope = :scope', ['scope' => StageWatchScene::STAGE_ROOM]);
        self::assertIsString($stageMeeting);
        $deletes = $this->deletes();
        self::assertCount(1, $deletes, 'one participant deleted');
        self::assertStringContainsString('/meetings/' . $stageMeeting . '/participants/', $deletes[0], 'in the stage meeting');
        self::assertSame(0, $this->stageMembers());
        self::assertSame(1, $this->connection->fetchOne(
            "SELECT COUNT(*) FROM live_video_member m JOIN live_video_room r ON r.id = m.room_id WHERE r.scope LIKE 'hall:%' AND m.participant_id = :id",
            ['id' => OnlineStageScene::GUEST],
        ), 'the hall keeps them');
    }

    private function assertKeyRefused(): void
    {
        $this->askKey();
        self::assertResponseStatusCodeSame(409);
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true);
        self::assertIsArray($answer);
        self::assertSame('not_standing', $answer['error'] ?? null);
    }

    private function askKey(): void
    {
        $this->browser->request('POST', '/api/compete/' . self::NORA_TOKEN . '/stage/public-key', server: self::pageHeaders());
    }

    private function stageMembers(): int
    {
        $count = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM live_video_member m JOIN live_video_room r ON r.id = m.room_id WHERE r.scope = :scope AND m.participant_id = :id',
            ['scope' => StageWatchScene::STAGE_ROOM, 'id' => OnlineStageScene::GUEST],
        );
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @return list<string>
     */
    private function deletes(): array
    {
        return array_values(array_map(
            static fn (array $request): string => $request['url'],
            array_filter(RealtimeKitHttpMock::requests(), static fn (array $request): bool => $request['method'] === 'DELETE'),
        ));
    }

    /**
     * @return list<array{message: TidyStageMeeting, delay: null|int}>
     */
    private function planned(): array
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $planned = [];

        foreach ($transport->getSent() as $envelope) {
            $message = $envelope->getMessage();

            if ($message instanceof TidyStageMeeting) {
                $planned[] = ['message' => $message, 'delay' => $envelope->last(DelayStamp::class)?->getDelay()];
            }
        }

        return $planned;
    }

    private function round(): CompetitionRound
    {
        return self::getContainer()->get(CompetitionRoundRepository::class)->get(self::ROUND);
    }

    /**
     * @return array<string, string>
     */
    private static function pageHeaders(): array
    {
        return [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_REFERER' => 'http://localhost/',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ];
    }
}
