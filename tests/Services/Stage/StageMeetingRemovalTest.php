<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Stage;

use DateInterval;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Message\ScheduleRoundStart;
use SpeedPuzzling\Web\Message\TidyStageMeeting;
use SpeedPuzzling\Web\MessageHandler\TidyStageMeetingHandler;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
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
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * Whoever stops standing on the Stage is out of the day's public stage meeting, by the server (StageMeetingRemoval,
 * venue-parts.md §3 "As built: S") - a page that keeps publishing its puzzle camera there reaches no spectator: a host's
 * Thank you, the guest's Leave, their round's countdown (now, or at the moment a start further ahead makes them solving).
 * Only the stage meeting: the hall keeps them. The meeting's key is refused to anybody not standing at that moment.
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
