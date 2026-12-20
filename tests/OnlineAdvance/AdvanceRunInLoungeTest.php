<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Message\AnswerAdvanceRequest;
use SpeedPuzzling\Web\Message\AskToSolveInAdvance;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DropAdvanceRun;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\ShowLoungeCamera;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Tests\ConcurrentRequestsCache;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A solve recorded in advance and the lounge (venue-parts.md §7 "The lounge"): nobody sees the camera of somebody who is
 * filming a run right now, in no lounge - and who solved the round before it ran is not "still solving" while it runs.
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

    public function testWhoIsFilmingIsSeenInNoLounge(): void
    {
        $run = $this->scene->prepare();
        self::assertSame([self::ARTHUR, self::NORA, self::OLIVIA], $this->cameras());
        $this->hub()->reset();

        $run = $this->scene->start($run);

        // Out at once - not when an answer of before has run out - and every page is told, nothing about why
        self::assertSame([self::NORA, self::OLIVIA], $this->cameras());
        self::assertSame(['online.people', 'online.venue'], $this->signalled());
        self::assertSame('still_solving', $this->refusalOfCamera(self::ARTHUR));
        // Nor on the strip of the others of the morning round: it shows a camera without asking the lounge
        self::assertNotContains(self::MORNING, $this->access()->solvingRoundsAmong($this->day(), [self::ARTHUR])[self::ARTHUR] ?? [self::MORNING]);

        $this->scene->pass(70);
        $this->scene->done($run);
        self::assertSame([self::NORA, self::OLIVIA], $this->cameras(), 'the finished puzzle is still being photographed');
        $this->scene->pass(15);
        $this->hub()->reset();
        $this->scene->send($run);
        self::assertSame([self::ARTHUR, self::NORA, self::OLIVIA], $this->cameras());
        self::assertSame(['online.people', 'online.venue'], $this->signalled());
    }

    /**
     * A run nobody sent: over with its time, not for good
     */
    public function testARunLeftBehindHidesNobodyAfterItsTime(): void
    {
        $run = $this->scene->running();
        self::assertSame([self::NORA, self::OLIVIA], $this->cameras());
        $this->scene->pass((int) ceil(((int) $run->endsAtMs - $this->scene->nowMs()) / 1000) + 1);
        self::assertSame([self::ARTHUR, self::NORA, self::OLIVIA], $this->cameras());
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

            return [$row['filmingUntilMs'], $row['advance']];
        };
        $this->database->executeStatement("UPDATE competition_round SET starts_at = :now, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL, stopwatch_status = NULL WHERE id = :id", ['now' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s'), 'id' => $round['id']]);
        $this->cameraOn($there, $other, $round['id']);
        $inTheirLounge = function () use ($other, $there, $round): array {
            self::getContainer()->get(OnlinePresence::class)->seen($other, $there, 'laptop-' . $there, $this->scene->nowMs());

            return array_column(self::getContainer()->get(LoungeVenue::class)->of($this->day($round['id']))['cameras'], 'id');
        };
        // The people are one shared answer: read a moment before the start, it is not served after it
        self::assertSame([null, []], $known());
        self::assertSame([$there], $inTheirLounge());
        $run = $this->scene->start($this->scene->prepare(self::OLIVIA), self::OLIVIA);
        self::assertSame([$run->endsAtMs, []], $known());
        self::assertSame([], $inTheirLounge());
    }

    /**
     * The account is deleted while its run is on: the run counts for nothing, the live round is no longer solved
     */
    public function testADeletedAccountHasSolvedNothingAhead(): void
    {
        $this->scene->start($this->scene->prepare(self::OLIVIA), self::OLIVIA);
        $advance = static fn (): array => array_column(self::getContainer()->get(OnlinePeopleDirectory::class)->of(self::EVENT)['people'], 'advance', 'id');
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

        // Olivia is solving now, Nora is not in the round - and Arthur solved it weeks ago
        self::assertSame([self::ARTHUR, self::NORA], $this->cameras());
        self::assertNull($this->refusalOfCamera(self::ARTHUR));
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
     * The puzzle of a round still to come may lie on the table of whoever solved it: not for those who have it before them
     */
    public function testTheirCameraIsKeptFromWhoHasThePuzzleStillToSolve(): void
    {
        $this->scene->sent();

        self::assertSame([self::NORA, self::OLIVIA], $this->cameras(self::OLIVIA), 'Olivia is in the later round');
        self::assertSame([self::ARTHUR, self::NORA, self::OLIVIA], $this->cameras(self::NORA), 'Nora is not');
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
