<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Exceptions\StudioInviteRefused;
use SpeedPuzzling\Web\Message\AnswerAdvanceRequest;
use SpeedPuzzling\Web\Message\AnswerStudioInvite;
use SpeedPuzzling\Web\Message\AskToSolveInAdvance;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DropAdvanceRun;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\HideLoungeCamera;
use SpeedPuzzling\Web\Message\InviteToStudio;
use SpeedPuzzling\Web\Message\ReleaseAdvanceRuns;
use SpeedPuzzling\Web\Message\ShowLoungeCamera;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\Lounge\LoungeWall;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCamera;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Services\RoundStopwatchLiveUpdates;
use SpeedPuzzling\Web\Tests\ConcurrentRequestsCache;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\StudioInviteAnswer;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * A solve recorded in advance and the cameras (venue-parts.md §7 "The camera"): from "Show my code" until the round has
 * ended nobody but the hosts sees the camera of whoever solves or solved it in advance - in no lounge, on no strip, on no
 * wall, whoever looks. It comes back by their own tap only. And who solved the round before it ran is not "still solving"
 * while it runs.
 *
 * Another online round of the event was this morning, so its lounge is open; the round solved in advance is three weeks
 * later. Olivia, Arthur and Nora sit in the lounge, their cameras on.
 */
final class AdvanceRunInLoungeTest extends KernelTestCase
{
    use BuildsAdvanceRunScene;
    use OverridesFeatureFlagEnv;

    private const string EVENT = AdvanceRunScene::COMPETITION;
    private const string LATER = AdvanceRunScene::ROUND;
    private const string MORNING = '018d0050-0000-7000-8000-00000000a001';
    private const string ARTHUR = AdvanceRunScene::PERSON;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string SOLVED_AHEAD = 'solved_ahead';
    private const string NORA = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;

    private AdvanceRunScene $scene;
    private Connection $database;

    protected function setUp(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        self::bootKernel();
        // The shared answers are really kept between two reads
        self::getContainer()->set('cache.app', new ConcurrentRequestsCache());
        $this->scene = $this->scene();
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->executeStatement('UPDATE online_entry SET active_device_id = NULL');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $later = $entityManager->find(CompetitionRound::class, self::LATER);
        self::assertNotNull($later);
        $now = self::getContainer()->get(ClockInterface::class)->now();
        $morning = new CompetitionRound(id: Uuid::fromString(self::MORNING), competition: $later->competition, name: 'Morning', minutesLimit: 60, startsAt: $now->modify('-30 minutes'), category: $later->category);
        $entityManager->persist($morning);
        $entityManager->persist(new OnlineRound(Uuid::uuid7(), $morning, $now->modify('-7 days'), null));
        $entityManager->flush();

        foreach ([self::OLIVIA, self::ARTHUR, self::NORA] as $participantId) {
            $this->enter($participantId, self::MORNING);
            $this->cameraOn($participantId);
        }

        $this->scene->allow();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    public function testTheCameraOfWhoSolvesAheadIsOffForEverybodyUntilTheRoundHasEnded(): void
    {
        self::assertSame([self::ARTHUR, self::NORA, self::OLIVIA], $this->cameras());
        $this->hub()->reset();
        $run = $this->scene->prepare();

        // Out at once - not when an answer of before has run out - and every page is told, nothing about why
        self::assertSame([self::NORA, self::OLIVIA], $this->cameras());
        self::assertSame(['online.people', 'online.venue'], $this->signalled());
        self::assertSame(self::SOLVED_AHEAD, $this->refusalOfCamera(self::ARTHUR));

        $run = $this->scene->start($run);
        self::assertSame('still_solving', $this->refusalOfCamera(self::ARTHUR), 'filming: not in the lounge at all');
        $this->scene->pass(70);
        $this->scene->done($run);
        $this->scene->pass(15);
        $this->hub()->reset();

        foreach (
            [
            'sent' => function () use (&$run): void {
                $run = $this->scene->send($run);
            },
            'refused' => function () use (&$run): void {
                $run = $this->scene->refuse($run);
            },
            'accepted' => function () use (&$run): void {
                $run = $this->scene->accept($run);
            },
            'the round runs' => fn () => $this->scene->roundRan(5),
            ] as $when => $happens
        ) {
            $happens();
            self::assertNotContains(self::ARTHUR, $this->cameras(), $when);
            self::assertSame(self::SOLVED_AHEAD, $this->refusalOfCamera(self::ARTHUR), $when);
            self::assertSame([], $this->signalled(), $when . ': nothing changes for anybody');
        }

        // Over: back by their own tap, never by itself
        $this->scene->roundRan(61);
        self::getContainer()->get(RoundStopwatchLiveUpdates::class)->stopwatchChanged(self::LATER);
        self::assertSame([self::NORA, self::OLIVIA], $this->cameras());
        self::assertNull($this->refusalOfCamera(self::ARTHUR));
        self::assertSame([self::ARTHUR, self::NORA, self::OLIVIA], $this->cameras());
    }

    /**
     * Nobody can compare two screens: it hangs on that person alone, not on who looks
     */
    public function testEverybodyGetsTheSameAnswer(): void
    {
        $this->scene->sent();
        $this->enter(self::NORA, self::LATER);
        $this->scene->pass(5);

        foreach ([null, self::OLIVIA, self::NORA, self::ARTHUR] as $viewer) {
            self::assertSame([self::NORA, self::OLIVIA], $this->cameras($viewer));
        }
    }

    /**
     * What another page is sent about them is what it is sent about somebody who turned their camera off - but for `strip`,
     * without which their evidence camera of a live round would be on others' strips
     */
    public function testOthersAreSentNoReason(): void
    {
        $this->database->executeStatement('UPDATE online_round SET video_enabled = true, participants_see_each_other = true WHERE round_id = :round', ['round' => self::MORNING]);
        $sent = function (): array {
            $this->cameras();
            $olivia = self::getContainer()->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);
            $people = array_column(self::getContainer()->get(OnlinePeople::class)->forParticipant($olivia)['people'], null, 'id');
            $strip = $people[self::ARTHUR]['strip'] ?? false;
            unset($people[self::ARTHUR]['strip']);
            $venue = self::getContainer()->get(LoungeVenue::class)->forViewer($this->day(), [], self::OLIVIA, $olivia->round);
            unset($venue['builtAtMs']);

            return [$strip, $people, $venue];
        };
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new HideLoungeCamera(self::EVENT, $this->day()->scope, self::ARTHUR));
        $this->scene->pass(4);
        $tapped = $sent();
        $this->scene->accept($this->scene->sent());
        $this->scene->pass(4);
        $ahead = $sent();

        self::assertSame([true, false], [$tapped[0], $ahead[0]]);
        self::assertSame($tapped[1], $ahead[1]);
        self::assertSame($tapped[2], $ahead[2]);
    }

    /**
     * A code that was never used: after its half an hour the start needs a new one, and the camera is theirs again
     */
    public function testACodeNobodyUsedBlocksNobodyForGood(): void
    {
        $this->scene->prepare();
        $this->scene->pass(29 * 60);
        self::assertSame(self::SOLVED_AHEAD, $this->refusalOfCamera(self::ARTHUR));
        $this->scene->pass(2 * 60);
        self::assertSame([self::NORA, self::OLIVIA], $this->cameras(), 'not by itself');
        self::assertNull($this->refusalOfCamera(self::ARTHUR));
        self::assertContains(self::ARTHUR, $this->cameras());

        // A new code: off again
        $this->scene->prepare();
        self::assertNotContains(self::ARTHUR, $this->cameras());
    }

    /**
     * A run left behind is a run of a round that has not ended
     */
    public function testARunLeftBehindKeepsTheCameraOffToo(): void
    {
        $run = $this->scene->running();
        $this->scene->pass((int) ceil(((int) $run->endsAtMs - $this->scene->nowMs()) / 1000) + 1);
        self::assertSame([self::NORA, self::OLIVIA], $this->cameras());
        self::assertSame(self::SOLVED_AHEAD, $this->refusalOfCamera(self::ARTHUR));
    }

    /**
     * Put off and made official by hand: there is nothing left to wait for
     */
    public function testARunReleasedByHandBlocksNobody(): void
    {
        $this->scene->accept($this->scene->sent());
        $this->database->executeStatement("UPDATE competition_round SET starts_at = :past WHERE id = :round", ['past' => self::getContainer()->get(ClockInterface::class)->now()->modify('-1 day')->format('Y-m-d H:i:s'), 'round' => self::LATER]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame(self::SOLVED_AHEAD, $this->refusalOfCamera(self::ARTHUR));
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ReleaseAdvanceRuns(self::EVENT, self::LATER, byHand: true), [new ReceivedStamp('async')]);
        self::assertNull($this->refusalOfCamera(self::ARTHUR));
    }

    /**
     * The same people in every place that lists cameras: Arthur solved a later round in advance and solves this one live,
     * his camera in the hall for the hosts; Nora and Olivia are there as ever
     */
    public function testNoPlaceShowsTheirCamera(): void
    {
        $this->database->executeStatement('UPDATE online_round SET video_enabled = true, participants_see_each_other = true, studio_enabled = true WHERE round_id = :round', ['round' => self::MORNING]);
        $this->database->executeStatement("UPDATE online_round SET camera_mode = 'required'");
        $this->database->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = :at WHERE id = :round", ['at' => self::getContainer()->get(ClockInterface::class)->now()->modify('-5 minutes')->format('Y-m-d H:i:s'), 'round' => self::MORNING]);
        $this->database->executeStatement("INSERT INTO online_entry (id, entry_id, active_device_id, review_status, first_seen_at) SELECT gen_uuid_v7(), id, :device, 'pending', :at FROM competition_participant_round WHERE participant_id = :arthur AND round_id = :round", ['at' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s'), 'device' => 'arthurs-phone', 'arthur' => self::ARTHUR, 'round' => self::MORNING]);
        self::assertSame(['strip' => true, 'wall' => true, 'studio' => true, 'organiser' => true, 'hostsOnly' => null], $this->placesShowingArthur());

        $this->scene->sent();

        self::assertSame(['strip' => false, 'wall' => false, 'studio' => false, 'organiser' => true, 'hostsOnly' => $this->nameOf(self::LATER)], $this->placesShowingArthur());
        self::assertNotContains(self::ARTHUR, $this->cameras(self::OLIVIA));
    }

    public function testAPairIsFilmingTogether(): void
    {
        $team = Uuid::uuid7()->toString();
        $this->database->executeStatement("UPDATE competition_round SET category = 'duo', team_size = 2 WHERE id = :round", ['round' => self::LATER]);
        $this->database->executeStatement('INSERT INTO competition_team (id, round_id, name) VALUES (:id, :round, :name)', ['id' => $team, 'round' => self::LATER, 'name' => 'Two Corners']);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE round_id = :round', ['team' => $team, 'round' => self::LATER]);
        $this->database->executeStatement('UPDATE competition_team SET online_captain_round_id = :captain WHERE id = :team', ['team' => $team, 'captain' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->scene->start($this->scene->prepare(self::OLIVIA), self::OLIVIA);

        self::assertSame([self::NORA], $this->cameras());
        $this->scene->pass(70 * 60);
        self::assertSame([self::NORA], $this->cameras());
    }

    /**
     * The same person in another event of the day: their account is what both know
     */
    public function testTheLoungeOfAnotherEventKnowsToo(): void
    {
        $round = $this->database->fetchAssociative("SELECT id, competition_id FROM competition_round WHERE competition_id <> :id AND category = 'solo' ORDER BY id LIMIT 1", ['id' => self::EVENT]);
        self::assertIsArray($round);
        self::assertIsString($round['id']);
        self::assertIsString($round['competition_id']);
        $other = strtolower($round['competition_id']);
        $this->database->executeStatement('UPDATE competition SET is_online = true WHERE id = :id', ['id' => $other]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EnableOnlineRound($other, $round['id'], AdvanceRunScene::HOST));
        $there = Uuid::uuid7()->toString();
        $this->database->executeStatement("INSERT INTO competition_participant (id, name, competition_id, player_id, source) VALUES (:id, 'Olivia Elsewhere', :event, :player, 'imported')", ['id' => $there, 'event' => $other, 'player' => PlayerFixture::PLAYER_REGULAR]);
        $known = static function () use ($other, $there): array {
            $row = array_find(self::getContainer()->get(OnlinePeopleDirectory::class)->of($other)['people'], static fn (array $row): bool => $row['id'] === $there);
            self::assertNotNull($row);

            return [$row['filmingUntilMs'], self::getContainer()->get(AdvanceCamera::class)->staysOffFor($row) !== null];
        };
        $this->database->executeStatement("UPDATE competition_round SET starts_at = :now, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL, stopwatch_status = NULL WHERE id = :id", ['now' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s'), 'id' => $round['id']]);
        $this->cameraOn($there, $other, $round['id']);
        $inTheirLounge = function () use ($other, $there, $round): array {
            self::getContainer()->get(OnlinePresence::class)->seen($other, $there, 'laptop-' . $there, $this->scene->nowMs());

            return array_column(self::getContainer()->get(LoungeVenue::class)->of($this->day($round['id']))['cameras'], 'id');
        };
        // The people are one shared answer: read a moment before the start, it is not served after it
        self::assertSame([null, false], $known());
        self::assertSame([$there], $inTheirLounge());
        $run = $this->scene->start($this->scene->prepare(self::OLIVIA), self::OLIVIA);
        self::assertSame([$run->endsAtMs, true], $known());
        self::assertSame([], $inTheirLounge());
        // Until the round has ended there, whatever happens here
        $this->scene->pass(70 * 60);
        self::assertTrue($known()[1]);
        $this->scene->roundRan(61);
        $this->scene->pass(4);
        self::assertFalse($known()[1]);
    }

    /**
     * The account is deleted while its run is on: the run counts for nothing, the live round is no longer solved
     */
    public function testADeletedAccountHasSolvedNothingAhead(): void
    {
        $this->scene->start($this->scene->prepare(self::OLIVIA), self::OLIVIA);
        $advance = static fn (): array => array_map(
            static fn (array $ahead): array => array_column($ahead, 'round'),
            array_column(self::getContainer()->get(OnlinePeopleDirectory::class)->of(self::EVENT)['people'], 'ahead', 'id'),
        );
        self::assertSame([self::LATER], $advance()[self::OLIVIA]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));
        self::assertNotContains([self::LATER], $advance());
    }

    /**
     * Without a camera in a lounge nothing is told to anybody, and what others are sent about them stays as it was
     */
    public function testWithoutACameraNobodyCanTell(): void
    {
        $this->database->executeStatement('DELETE FROM online_lounge_camera WHERE participant_id = :id', ['id' => self::ARTHUR]);
        $this->hub()->reset();
        $run = $this->scene->accept($this->scene->sent());
        self::assertSame([], $this->signalled());

        $this->scene->roundRan(5);
        self::assertSame([self::ARTHUR => [self::LATER]], $this->access()->solvingRoundsAmong($this->day(), [self::ARTHUR]), 'on the strip like anybody who has not turned up');
        self::assertSame([], $this->access()->stillSolvingAmong($this->day(), [self::ARTHUR]), 'their own lounge knows better');
        self::assertTrue($run->isHeld());
    }

    public function testWhoSolvedInAdvanceIsNotSolvingWhileTheRoundRuns(): void
    {
        $this->scene->accept($this->scene->sent());
        $this->scene->roundRan(5);

        // Olivia is solving now, Nora is not in the round - and Arthur solved it weeks ago: in the lounge, without a camera
        self::assertSame([self::NORA], $this->cameras());
        self::assertSame(self::SOLVED_AHEAD, $this->refusalOfCamera(self::ARTHUR));
        self::assertSame('still_solving', $this->refusalOfCamera(self::OLIVIA));
    }

    /**
     * The host dropped the run (no Done in it): the live round is theirs again, and they are solving it
     */
    public function testADroppedRunLeavesThemSolvingTheLiveRound(): void
    {
        $run = $this->scene->running();
        $this->scene->pass(31 * 60);
        $this->scene->roundRan(5);
        self::assertNotContains(self::ARTHUR, $this->cameras());
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DropAdvanceRun(self::EVENT, self::LATER, $run->id->toString(), AdvanceRunScene::HOST, $run->status));

        self::assertSame([self::ARTHUR => true], $this->access()->stillSolvingAmong($this->day(), [self::ARTHUR]));
        self::assertNotContains(self::ARTHUR, $this->cameras());
    }

    /**
     * The host's yes puts somebody of the event into the round: the open pages are told, as by every other way in
     */
    public function testAYesThatEntersSomebodyOfTheEventIsTold(): void
    {
        $this->scene->allow(OnlineAdvanceAccess::Link);
        $request = Uuid::uuid7()->toString();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new AskToSolveInAdvance($request, self::EVENT, self::LATER, 'Nora Notoken', null, OnlineToken::generate()));
        $this->hub()->reset();

        $bus->dispatch(new AnswerAdvanceRequest(self::EVENT, self::LATER, $request, AdvanceRunScene::HOST, true, self::NORA));

        self::assertSame(['online.board', 'online.people', 'online.venue'], $this->signalled());
    }

    /**
     * @return array{strip: bool, wall: bool, studio: bool, organiser: bool, hostsOnly: null|string}
     */
    private function placesShowingArthur(): array
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->clear();
        $olivia = $container->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);
        self::assertSame(self::MORNING, $olivia->round?->id->toString());
        $people = $container->get(OnlinePeople::class);
        $seen = array_column($people->forParticipant($olivia)['people'], null, 'id');
        self::assertTrue($seen[self::NORA]['strip'] ?? false);
        $wall = array_column($container->get(LoungeWall::class)->forViewer($olivia, []), 'id');
        self::assertContains(self::NORA, $wall);
        $organiser = array_column($people->forOrganiser($olivia->round)['people'], 'video', 'id');

        try {
            $container->get(MessageBusInterface::class)->dispatch(new InviteToStudio(self::EVENT, self::MORNING, self::ARTHUR, AdvanceRunScene::HOST));
            $studio = true;
            $this->database->executeStatement('DELETE FROM studio_invite');
        } catch (StudioInviteRefused $refused) {
            self::assertSame(self::SOLVED_AHEAD, $refused->reason);
            $studio = false;
        }

        return [
            'strip' => $seen[self::ARTHUR]['strip'] ?? false,
            'wall' => in_array(self::ARTHUR, $wall, true),
            'studio' => $studio,
            'organiser' => ($organiser[self::ARTHUR] ?? null) !== null,
            'hostsOnly' => $people->forParticipant($container->get(OnlineAccess::class)->forToken(AdvanceRunScene::TOKEN))['cameraHostsOnly'],
        ];
    }

    private function nameOf(string $roundId): string
    {
        $name = $this->database->fetchOne('SELECT name FROM competition_round WHERE id = :id', ['id' => $roundId]);
        self::assertIsString($name);

        return $name;
    }

    /**
     * On air when they ask for their code: off the air, by the host's own "Thank you"
     */
    public function testAGuestOnAirGoesOffTheAir(): void
    {
        $this->database->executeStatement('UPDATE online_round SET video_enabled = true, studio_enabled = true WHERE round_id = :round', ['round' => self::MORNING]);
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new InviteToStudio(self::EVENT, self::MORNING, self::ARTHUR, AdvanceRunScene::HOST));
        $invite = $this->database->fetchOne('SELECT id FROM studio_invite');
        self::assertIsString($invite);
        $bus->dispatch(new AnswerStudioInvite($invite, self::ARTHUR, StudioInviteAnswer::Join));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->scene->prepare();

        self::assertSame('ended', $this->database->fetchOne('SELECT status FROM studio_invite'));
    }

    private function enter(string $participantId, string $roundId): void
    {
        $this->database->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (gen_uuid_v7(), :participant, :round)', ['participant' => $participantId, 'round' => $roundId]);
    }

    private function cameraOn(string $participantId, string $event = self::EVENT, string $round = self::MORNING): void
    {
        $this->database->executeStatement(
            'INSERT INTO online_lounge_camera (id, competition_id, scope, participant_id, custom_participant_id, shown_at, presence_round_id, presence_key)
             VALUES (gen_uuid_v7(), :event, :scope, :participant, :video, :at, :round, :device)',
            ['event' => $event, 'scope' => $this->day($round)->scope, 'participant' => $participantId, 'video' => 'p:' . $participantId, 'at' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s'), 'round' => $round, 'device' => 'laptop-' . $participantId],
        );
    }

    /**
     * @param null|string $viewer as this participant sees them - null: the shared answer
     * @return list<string>
     */
    private function cameras(null|string $viewer = null): array
    {
        // Their pages were there all the time, the test's clock leaps
        $this->database->executeStatement('UPDATE online_lounge_camera SET shown_at = :now', ['now' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s')]);

        foreach ([self::OLIVIA, self::ARTHUR, self::NORA] as $participantId) {
            self::getContainer()->get(OnlinePresence::class)->seen(self::EVENT, $participantId, 'laptop-' . $participantId, $this->scene->nowMs());
        }

        $day = $this->day();
        $venue = self::getContainer()->get(LoungeVenue::class);
        $cameras = array_column(($viewer === null ? $venue->of($day) : $venue->forViewer($day, [], $viewer, $day->firstRound()))['cameras'], 'id');
        // By name: Arthur, Nora, Olivia
        $order = [self::ARTHUR, self::NORA, self::OLIVIA];
        usort($cameras, static fn (string $a, string $b): int => array_search($a, $order, true) <=> array_search($b, $order, true));

        return $cameras;
    }

    private function refusalOfCamera(string $participantId): null|string
    {
        try {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new ShowLoungeCamera(self::EVENT, $this->day()->scope, self::LATER, $participantId, 'p:' . $participantId, 'laptop-' . $participantId));
        } catch (HandlerFailedException $exception) {
            $refusal = $exception->getPrevious();
            self::assertInstanceOf(LoungeRefused::class, $refusal);

            return $refusal->reason;
        }

        // As the controller does
        self::getContainer()->get(LoungeSignal::class)->venueChanged($this->day());

        return null;
    }

    private function access(): LoungeAccess
    {
        return self::getContainer()->get(LoungeAccess::class);
    }

    private function day(string $round = self::MORNING): LoungeDay
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $entity = $entityManager->find(CompetitionRound::class, $round);
        self::assertNotNull($entity);
        $day = self::getContainer()->get(LoungeDays::class)->ofRound($entity);
        self::assertNotNull($day);

        return $day;
    }

    /**
     * @return list<string> the types of the online signals, each once
     */
    private function signalled(): array
    {
        $types = [];

        foreach ($this->hub()->getPublishedUpdates() as $update) {
            $data = json_decode($update->getData(), true);

            if (is_array($data) && is_string($data['type'] ?? null) && str_starts_with($data['type'], 'online.')) {
                $types[$data['type']] = true;
            }
        }

        ksort($types);

        return array_keys($types);
    }

    private function hub(): NullMercureHub
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);

        return $hub;
    }
}
