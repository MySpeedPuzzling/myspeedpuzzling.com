<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\BanFromLiveVideo;
use SpeedPuzzling\Web\Message\ConvertCompetitionToSeries;
use SpeedPuzzling\Web\Message\DeleteCompetition;
use SpeedPuzzling\Web\Message\DeleteCompetitionSeries;
use SpeedPuzzling\Web\Message\DeleteLiveVideoPeopleOfDeletedEvent;
use SpeedPuzzling\Web\Message\PruneLiveVideoPeople;
use SpeedPuzzling\Web\MessageHandler\DeleteLiveVideoPeopleOfDeletedEventHandler;
use SpeedPuzzling\Web\MessageHandler\PruneLiveVideoPeopleHandler;
use SpeedPuzzling\Web\Query\GetLiveVideoMeetings;
use SpeedPuzzling\Web\Results\PrunedLiveVideoPeople;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoPeopleRemoval;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitApi;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitSettings;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The people at RealtimeKit go 7 days after the event (docs/features/online-competitions/venue.md §2.8; the privacy policy says
 * so): everybody its meetings have, also somebody our own table does not know - never before the event is really over,
 * never from under somebody who is connected, and a failure waits for the next day with one log line. A deleted event's
 * go at once.
 */
final class PruneLiveVideoPeopleHandlerTest extends KernelTestCase
{
    use EventPhotoCleanUpScenario;

    private const string EVENT = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;

    private Connection $database;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        self::bootKernel();
        RealtimeKitHttpMock::reset();
        $this->database = self::getContainer()->get(Connection::class);
        $this->now = self::getContainer()->get(ClockInterface::class)->now();
    }

    public function testEverybodyOfTheEventGoesAWeekAfterItAndTheRoomIsForgotten(): void
    {
        $this->eventEnded('-8 days');
        $hall = $this->room('hall:' . self::EVENT . ':2026-01-01', 'hall-meeting');
        $this->member($hall, 'p:' . self::OLIVIA, 'olivia-there');
        RealtimeKitHttpMock::inMeeting('hall-meeting', [
            'olivia-there' => 'p:' . self::OLIVIA,
            'host-there' => 'h:0123456789abcdef',
            // Made in a race, never written down here
            'twin-there' => 'p:' . self::OLIVIA,
            'viewer-there' => 's:0123456789abcdef',
            // A participant who only listened: somebody, unlike the spectator
            'listener-there' => 'l:0123456789abcdef',
        ]);

        $pruned = $this->prune();

        self::assertEquals(new PrunedLiveVideoPeople(rooms: 1, participants: 4), $pruned);
        self::assertSame(['viewer-there' => 's:0123456789abcdef'], RealtimeKitHttpMock::participantsOf('hall-meeting'), 'A hidden viewer leads to nobody and stays');
        self::assertSame([], $this->database->fetchFirstColumn('SELECT id FROM live_video_room'));
        self::assertSame([], $this->database->fetchFirstColumn('SELECT id FROM live_video_member'));

        // The next day asks RealtimeKit nothing about it any more
        $asked = count(RealtimeKitHttpMock::requests());
        self::assertEquals(new PrunedLiveVideoPeople(rooms: 0, participants: 0), $this->prune());
        self::assertCount($asked, RealtimeKitHttpMock::requests());
    }

    public function testTheListIsReadToItsEnd(): void
    {
        $this->eventEnded('-8 days');
        $this->room('hall:' . self::EVENT . ':2026-01-01', 'hall-meeting');
        $people = [];

        for ($i = 1; $i <= RealtimeKitApi::PARTICIPANTS_PER_PAGE + 5; $i++) {
            $people['person-' . $i] = 'p:' . $i;
        }

        RealtimeKitHttpMock::inMeeting('hall-meeting', $people);

        self::assertSame(count($people), $this->prune()->participants);
        self::assertSame([], RealtimeKitHttpMock::participantsOf('hall-meeting'));
    }

    public function testAnEventThatIsNotOverForAWeekKeepsEverybody(): void
    {
        $this->room('hall:' . self::EVENT . ':2026-01-01', 'hall-meeting');

        $this->eventEnded('-6 days');
        self::assertSame(0, $this->prune()->rooms, 'six days');

        // The hall of an old day, the event moved to a later one
        $this->eventEnded('+10 days');
        self::assertSame(0, $this->prune()->rooms, 'moved');

        // Over by its date, but a round is still to come
        $this->eventEnded('-30 days');
        $this->database->update('competition_round', ['starts_at' => $this->now->modify('+1 day')], ['id' => self::ROUND], ['starts_at' => Types::DATETIME_IMMUTABLE]);
        self::assertSame(0, $this->prune()->rooms, 'one more round');

        self::assertSame([], RealtimeKitHttpMock::requests());
    }

    public function testAStudioWaitsForItsRoundAlsoInAnotherEvent(): void
    {
        $this->eventEnded('-30 days');
        $this->room('studio:' . self::ROUND, 'studio-meeting');
        $this->database->update('competition_round', [
            'competition_id' => CompetitionFixture::COMPETITION_WJPC_2024,
            'starts_at' => $this->now->modify('+1 day'),
        ], ['id' => self::ROUND], ['starts_at' => Types::DATETIME_IMMUTABLE]);

        self::assertSame(0, $this->prune()->rooms);

        $this->database->update('competition_round', ['starts_at' => $this->now->modify('-9 days')], ['id' => self::ROUND], ['starts_at' => Types::DATETIME_IMMUTABLE]);

        self::assertSame(1, $this->prune()->rooms);
    }

    public function testARoomMadeTodayOrWithSomebodyInItWaits(): void
    {
        $this->eventEnded('-30 days');
        $this->room('hall:' . self::EVENT . ':2026-01-01', 'new-meeting', madeOn: '-1 hour');

        self::assertEquals(new PrunedLiveVideoPeople(rooms: 0, participants: 0), $this->prune());

        $this->room('studio:' . self::ROUND, 'busy-meeting');
        RealtimeKitHttpMock::inMeeting('busy-meeting', ['olivia-there' => 'p:' . self::OLIVIA]);
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer(['live_participants' => 1]));

        self::assertEquals(new PrunedLiveVideoPeople(rooms: 0, participants: 0, inUse: 1), $this->prune());
        self::assertCount(1, RealtimeKitHttpMock::participantsOf('busy-meeting'));
    }

    public function testAFailureStaysForTheNextDayAndIsLoggedOnce(): void
    {
        $this->eventEnded('-8 days');
        $this->room('hall:' . self::EVENT . ':2026-01-01', 'first-meeting', madeOn: '-12 days');
        $this->room('hall:' . self::EVENT . ':2026-01-02', 'second-meeting', madeOn: '-11 days');
        $this->room('studio:' . self::ROUND, 'third-meeting', madeOn: '-10 days');
        RealtimeKitHttpMock::inMeeting('third-meeting', ['olivia-there' => 'p:' . self::OLIVIA]);

        // Two rooms RealtimeKit has trouble with do not keep the third one waiting
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer([], 500), RealtimeKitHttpMock::answer([], 500));
        $log = new TestHandler();
        self::assertEquals(new PrunedLiveVideoPeople(rooms: 1, participants: 1, failed: 2), $this->prune($log));
        self::assertCount(1, $log->getRecords());
        self::assertTrue($log->hasWarningRecords());

        // Too many requests: the run ends, nothing else is asked
        RealtimeKitHttpMock::reset();
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer([], 429));
        $log = new TestHandler();
        self::assertEquals(new PrunedLiveVideoPeople(rooms: 0, participants: 0, failed: 1, left: 1), $this->prune($log));
        self::assertCount(1, RealtimeKitHttpMock::requests());
        self::assertCount(1, $log->getRecords());

        // The next day
        $log = new TestHandler();
        self::assertSame(2, $this->prune($log)->rooms);
        self::assertSame([], $log->getRecords());
    }

    public function testAMeetingThatIsGoneIsDoneAndA404AloneIsNot(): void
    {
        $this->eventEnded('-8 days');
        $this->room('hall:' . self::EVENT . ':2026-01-01', 'hall-meeting');

        // The list says 404, the meeting itself is there
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer(['live_participants' => 0]), RealtimeKitHttpMock::notFound(), RealtimeKitHttpMock::answer(['id' => 'hall-meeting']));
        self::assertSame(1, $this->prune()->failed);

        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::notFound(), RealtimeKitHttpMock::notFound(), RealtimeKitHttpMock::notFound());
        self::assertSame(1, $this->prune()->rooms);
    }

    public function testARoomOfAnotherAppIsNotTouchedAndABanStays(): void
    {
        $this->eventEnded('-8 days');
        $this->room('hall:' . self::EVENT . ':2026-01-01', 'other-app-meeting', app: 'another-app');
        $this->room('studio:' . self::ROUND, 'studio-meeting');
        $this->bus()->dispatch(new BanFromLiveVideo(Uuid::uuid7()->toString(), self::EVENT, self::OLIVIA, PlayerFixture::PLAYER_ADMIN, null));

        self::assertSame(1, $this->prune()->rooms);
        self::assertSame(['other-app-meeting'], $this->database->fetchFirstColumn('SELECT provider_meeting_id FROM live_video_room'));
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM live_video_ban'));
    }

    public function testWithoutAnAppNothingHappensQuietly(): void
    {
        $this->eventEnded('-8 days');
        $this->room('hall:' . self::EVENT . ':2026-01-01', 'hall-meeting');
        $log = new TestHandler();

        self::assertEquals(new PrunedLiveVideoPeople(rooms: 0, participants: 0), $this->prune($log, new RealtimeKitSettings()));
        self::assertSame([], RealtimeKitHttpMock::requests());
        self::assertSame([], $log->getRecords());
    }

    public function testThePeopleOfADeletedEventGoToo(): void
    {
        $this->room('hall:' . self::EVENT . ':2026-01-01', 'hall-meeting');

        $this->bus()->dispatch(new DeleteCompetition(competitionId: self::EVENT));

        $queued = self::queued(DeleteLiveVideoPeopleOfDeletedEvent::class);
        self::assertCount(1, $queued);
        self::assertSame(['hall-meeting'], $queued[0]->meetingIds);
        self::assertSame([], $this->database->fetchFirstColumn('SELECT id FROM live_video_room'));

        RealtimeKitHttpMock::inMeeting('hall-meeting', ['olivia-there' => 'p:' . self::OLIVIA]);
        $handler = self::getContainer()->get(DeleteLiveVideoPeopleOfDeletedEventHandler::class);
        $handler($queued[0]);
        self::assertSame([], RealtimeKitHttpMock::participantsOf('hall-meeting'));

        // A failure is Messenger's to retry
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer([], 500));
        $this->expectException(RealtimeKitRequestFailed::class);
        $handler($queued[0]);
    }

    /**
     * Its round is another event's now: that event's people may be in it (MoveRoundToCompetitionHandler)
     */
    public function testAStudioWhoseRoundBelongsToAnotherEventStaysWhenItsOldEventGoes(): void
    {
        $old = CompetitionFixture::COMPETITION_RECURRING_ONLINE;
        $this->room('studio:' . self::ROUND, 'moved-studio', event: $old);
        $this->bus()->dispatch(new DeleteCompetition(competitionId: $old));
        self::assertSame([], self::queued(DeleteLiveVideoPeopleOfDeletedEvent::class));
    }

    public function testThePeopleOfADeletedSeriesAndOfAnEventTurnedIntoASeriesGoToo(): void
    {
        $edition = $this->database->fetchOne('SELECT id FROM competition WHERE series_id = :id LIMIT 1', ['id' => CompetitionSeriesFixture::SERIES_EJJ]);
        self::assertIsString($edition);
        $this->room('hall:' . $edition . ':2026-01-01', 'edition-meeting', event: $edition);
        $this->bus()->dispatch(new DeleteCompetitionSeries(seriesId: CompetitionSeriesFixture::SERIES_EJJ));

        $event = CompetitionFixture::COMPETITION_RECURRING_ONLINE;
        $this->room('hall:' . $event . ':2026-01-01', 'event-meeting', event: $event);
        $this->database->executeStatement('DELETE FROM competition_round_puzzle WHERE round_id IN (SELECT id FROM competition_round WHERE competition_id = :id)', ['id' => $event]);
        $this->database->executeStatement('DELETE FROM competition_round WHERE competition_id = :id', ['id' => $event]);
        $this->bus()->dispatch(new ConvertCompetitionToSeries(competitionId: $event, seriesId: Uuid::uuid7(), keepAsEdition: false, dropParticipants: true));

        self::assertSame([['edition-meeting'], ['event-meeting']], array_map(
            static fn (DeleteLiveVideoPeopleOfDeletedEvent $message): array => $message->meetingIds,
            self::queued(DeleteLiveVideoPeopleOfDeletedEvent::class),
        ));
    }

    private function prune(null|TestHandler $log = null, null|RealtimeKitSettings $settings = null): PrunedLiveVideoPeople
    {
        $container = self::getContainer();
        $handler = new PruneLiveVideoPeopleHandler(
            $container->get(GetLiveVideoMeetings::class),
            $container->get(LiveVideoPeopleRemoval::class),
            $container->get(RealtimeKitApi::class),
            $settings ?? $container->get(RealtimeKitSettings::class),
            $this->bus(),
            $container->get(ClockInterface::class),
            new Logger('test', $log !== null ? [$log] : []),
        );

        return $handler(new PruneLiveVideoPeople(7));
    }

    /**
     * The event's day and its only round (60 minutes) at this moment
     */
    private function eventEnded(string $when): void
    {
        $at = $this->now->modify($when);
        $this->database->update('competition', ['date_from' => $at, 'date_to' => $at], ['id' => self::EVENT], ['date_from' => Types::DATETIME_IMMUTABLE, 'date_to' => Types::DATETIME_IMMUTABLE]);
        $this->database->update('competition_round', ['starts_at' => $at], ['id' => self::ROUND], ['starts_at' => Types::DATETIME_IMMUTABLE]);
    }

    private function room(string $scope, string $meetingId, string $madeOn = '-20 days', string $app = 'test-app', string $event = self::EVENT): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database->insert('live_video_room', [
            'id' => $id,
            'competition_id' => $event,
            'scope' => $scope,
            'kind' => explode(':', $scope)[0],
            'provider_app_id' => $app,
            'provider_meeting_id' => $meetingId,
            'created_at' => $this->now->modify($madeOn),
        ], ['created_at' => Types::DATETIME_IMMUTABLE]);

        return $id;
    }

    private function member(string $roomId, string $customId, string $providerId): void
    {
        $this->database->insert('live_video_member', [
            'id' => Uuid::uuid7()->toString(),
            'room_id' => $roomId,
            'custom_participant_id' => $customId,
            'provider_participant_id' => $providerId,
            'role' => 'puzzler',
            'name_hash' => 'x',
            'created_at' => $this->now,
        ], ['created_at' => Types::DATETIME_IMMUTABLE]);
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }
}
