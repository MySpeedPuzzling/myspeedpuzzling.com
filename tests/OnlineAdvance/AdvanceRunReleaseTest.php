<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Events\OfficialRoundResultsPublished;
use SpeedPuzzling\Web\EventSubscriber\OnlineRoundPublishedLiveUpdates;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\PublishOnlineRoundWhenDone;
use SpeedPuzzling\Web\Message\PublishRoundResults;
use SpeedPuzzling\Web\Message\ReleaseAdvanceRuns;
use SpeedPuzzling\Web\Message\ResetRoundStopwatch;
use SpeedPuzzling\Web\Message\StopRoundStopwatch;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Results\OnlineRoundPublishedByItself;
use SpeedPuzzling\Web\Services\OnlineRounds\FakeOnlineMediaStorage;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Value\OnlineAdvanceReleaseProblem;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * An accepted solve recorded in advance becomes official (venue-parts.md §7): planned by the round's real end, once, for a
 * team whose captain is gone too - and then everything that follows an official result follows it: the open pages, the
 * player's notification, the profile with the photo of Done.
 */
final class AdvanceRunReleaseTest extends KernelTestCase
{
    use BuildsAdvanceRunScene;
    use OverridesFeatureFlagEnv;

    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string TEAM = '018d0050-0000-7000-8000-000000000901';

    private AdvanceRunScene $scene;
    private Connection $database;

    protected function setUp(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        self::bootKernel();
        $this->scene = $this->scene();
        $this->database = self::getContainer()->get(Connection::class);
        $this->scene->allow();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    /**
     * The round is ended early: the release planned for the old end finds another clock, the one planned now does it - once
     */
    public function testEndNowPlansTheReleaseAgainAndItHappensOnce(): void
    {
        $this->scene->accept($this->scene->sent());
        $this->scene->roundRan(20);
        $plannedEndMs = $this->endsAtMs();
        $this->queue()->reset();
        $this->dispatch(new StopRoundStopwatch(AdvanceRunScene::ROUND));
        $planned = $this->queued(ReleaseAdvanceRuns::class);
        self::assertCount(1, $planned);
        self::assertSame(ReleaseAdvanceRuns::AFTER_END_MS, $planned[0]->last(DelayStamp::class)?->getDelay());

        $this->scene->pass(intdiv(ReleaseAdvanceRuns::AFTER_END_MS, 1000));
        self::assertCount(1, $this->released($planned[0]->getMessage()));
        self::assertSame(1800, $this->officialSeconds(OnlineRoundsFixture::ENTRY_ANONYMOUS));
        self::assertSame([], $this->released($planned[0]->getMessage()));
        self::assertSame([], $this->released(new ReleaseAdvanceRuns(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $plannedEndMs)), 'the one planned at the start');
    }

    /**
     * … and taken back with a Reset within the two minutes: nothing has become official, the run still waits
     */
    public function testAResetAfterEndNowReleasesNothing(): void
    {
        $run = $this->scene->accept($this->scene->sent());
        $this->scene->roundRan(20);
        $this->queue()->reset();
        $this->dispatch(new StopRoundStopwatch(AdvanceRunScene::ROUND));
        $planned = $this->queued(ReleaseAdvanceRuns::class);
        $this->scene->pass(60);
        $this->dispatch(new ResetRoundStopwatch(AdvanceRunScene::ROUND, AdvanceRunScene::COMPETITION));
        $this->scene->pass(60);

        self::assertSame([], $this->released($planned[0]->getMessage()));
        self::assertNull($this->officialSeconds(OnlineRoundsFixture::ENTRY_ANONYMOUS));
        self::assertTrue($this->fresh($run)->isHeld());
    }

    /**
     * The round was published, the host accepts afterwards: news for the player, and their own result with its photo
     */
    public function testAReleaseIntoAPublishedRoundTellsThePlayerAndGoesToTheProfileWithThePhoto(): void
    {
        $this->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => AdvanceRunScene::COMPETITION]);
        // A 3000-piece puzzle: four hours, so the time is a plausible one
        $this->database->executeStatement('UPDATE competition_round SET minutes_limit = 240 WHERE id = :id', ['id' => AdvanceRunScene::ROUND]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $run = $this->scene->sent(10_854, self::OLIVIA);
        $this->aRealPhoto($run);
        $this->scene->roundRan(250);
        $this->dispatch(new PublishRoundResults(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND));
        self::assertNull($this->officialSeconds(OnlineRoundsFixture::ENTRY_CONNECTED));
        $this->queue()->reset();

        $this->scene->accept($this->fresh($run));
        $release = $this->queued(ReleaseAdvanceRuns::class);
        self::assertCount(1, $release);
        self::assertCount(1, $this->released($release[0]->getMessage()));
        self::assertSame(10_854, $this->officialSeconds(OnlineRoundsFixture::ENTRY_CONNECTED));

        $news = $this->queued(OfficialRoundResultsPublished::class);
        self::assertCount(1, $news);
        $this->dispatch($news[0]->getMessage(), received: true);
        self::assertSame(1, $this->database->fetchOne(
            "SELECT COUNT(*) FROM notification WHERE type = 'OfficialResultPublished' AND player_id = :player AND target_competition_round_id = :round",
            ['player' => PlayerFixture::PLAYER_REGULAR, 'round' => AdvanceRunScene::ROUND],
        ));

        $profile = $this->queued(AddOnlineResultToProfile::class);
        self::assertNotEmpty($profile);
        $this->dispatch($profile[0]->getMessage(), received: true);
        $time = $this->database->fetchAssociative(
            'SELECT seconds_to_solve, competition_round_id, finished_puzzle_photo FROM puzzle_solving_time WHERE player_id = :player AND competition_round_id = :round',
            ['player' => PlayerFixture::PLAYER_REGULAR, 'round' => AdvanceRunScene::ROUND],
        );
        self::assertIsArray($time);
        self::assertSame(10_854, $time['seconds_to_solve']);
        self::assertNotNull($time['finished_puzzle_photo'], 'the photo of Done went with it');
    }

    /**
     * The captain holds the team's entry; their account is gone (a self-joined row is emptied), the partner's result is not
     */
    /**
     * A value a host types at the desk waits for the publishing before it goes to the profile (venue.md §4) - the released
     * recording is the player's own result, confirmed by a host: it goes at once, as after a live round. A value typed over it
     * waits again.
     */
    public function testAReleaseBeforeThePublishingGoesToTheProfileAtOnce(): void
    {
        $this->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => AdvanceRunScene::COMPETITION]);
        $this->database->executeStatement('UPDATE competition_round SET minutes_limit = 240 WHERE id = :id', ['id' => AdvanceRunScene::ROUND]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $run = $this->scene->sent(10_854, self::OLIVIA);
        $this->aRealPhoto($run);
        $this->scene->accept($this->fresh($run));
        $this->scene->roundRan(250);
        $this->queue()->reset();
        self::assertCount(1, $this->released());

        $profile = $this->queued(AddOnlineResultToProfile::class);
        self::assertNotEmpty($profile);
        $this->dispatch($profile[0]->getMessage(), received: true);
        $onProfile = fn (): mixed => $this->database->fetchOne(
            'SELECT seconds_to_solve FROM puzzle_solving_time WHERE player_id = :player AND competition_round_id = :round',
            ['player' => PlayerFixture::PLAYER_REGULAR, 'round' => AdvanceRunScene::ROUND],
        );
        self::assertSame(10_854, $onProfile());

        $this->database->executeStatement('UPDATE competition_participant_round SET result_seconds = 11000 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->dispatch($profile[0]->getMessage(), received: true);
        self::assertSame(10_854, $onProfile());
    }

    public function testATeamGetsItsResultAlthoughTheCaptainDeletedTheAccount(): void
    {
        $this->pair();
        $run = $this->scene->accept($this->pairsRun(), seconds: 1750);
        $this->database->executeStatement("UPDATE competition_participant SET source = 'self_joined' WHERE id = :id", ['id' => self::OLIVIA]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertNotNull($this->database->fetchOne('SELECT deleted_at FROM competition_participant WHERE id = :id', ['id' => self::OLIVIA]), 'the captain\'s row is emptied');

        $this->scene->roundRan(61);
        self::assertSame(['team:' . self::TEAM], $this->released());
        self::assertSame(1750, $this->database->fetchOne('SELECT result_seconds FROM competition_team WHERE id = :id', ['id' => self::TEAM]));
        self::assertNotNull($this->fresh($run)->releasedAt);
    }

    /**
     * … the organiser's row of the captain stays on the list without the account - the same
     */
    public function testATeamGetsItsResultAlthoughTheCaptainsRowLostItsAccount(): void
    {
        $this->pair();
        $this->scene->accept($this->pairsRun(), seconds: 1750);
        $this->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));
        $this->scene->roundRan(61);

        self::assertSame(['team:' . self::TEAM], $this->released());
    }

    public function testATeamNobodyIsLeftOfGetsNone(): void
    {
        $this->pair();
        $run = $this->scene->accept($this->pairsRun(), seconds: 1750);
        $this->database->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ' WHERE id IN (:a, :b)', ['a' => self::OLIVIA, 'b' => AdvanceRunScene::PERSON]);
        $this->scene->roundRan(61);

        self::assertSame([], $this->released());
        self::assertSame(OnlineAdvanceReleaseProblem::Refused, $this->fresh($run)->releaseProblem);
    }

    /**
     * Another process released it while this one had already read it (a host's click and the planned message together)
     */
    public function testTwoReleasesAtOnceRecordItOnce(): void
    {
        $run = $this->scene->accept($this->scene->sent());
        $this->scene->roundRan(61);
        $held = $this->fresh($run);
        self::assertTrue($held->isHeld());
        $this->database->executeStatement('UPDATE online_advance_run SET released_at = ' . TestClock::SQL_NOW . ' WHERE id = :run', ['run' => $run->id->toString()]);

        self::assertSame([], $this->released());
        self::assertNull($this->officialSeconds(OnlineRoundsFixture::ENTRY_ANONYMOUS), 'what the other one recorded is not recorded over');
    }

    /**
     * A release that failed half way (a lost connection) leaves nothing behind; the retry releases everybody once. And a run
     * that cannot be released never holds the others up.
     */
    public function testARetryAfterAFailureReleasesEverybodyOnce(): void
    {
        $this->scene->accept($this->scene->sent());
        $other = $this->scene->accept($this->scene->sent(1500, self::OLIVIA));
        $this->scene->roundRan(61);
        $this->database->beginTransaction();
        self::assertCount(2, $this->released());
        $this->database->rollBack();
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertNull($this->officialSeconds(OnlineRoundsFixture::ENTRY_ANONYMOUS));

        // Meanwhile the desk typed another time for one of them
        $this->database->executeStatement('UPDATE competition_participant_round SET result_seconds = 2000 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        self::assertCount(1, $this->released());
        self::assertSame(1800, $this->officialSeconds(OnlineRoundsFixture::ENTRY_ANONYMOUS));
        self::assertSame(OnlineAdvanceReleaseProblem::OtherResult, $this->fresh($other)->releaseProblem);

        $this->database->executeStatement('UPDATE competition_participant_round SET result_seconds = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertCount(1, $this->released());
        self::assertSame(1500, $this->officialSeconds(OnlineRoundsFixture::ENTRY_CONNECTED));
        self::assertSame([], $this->released());
    }

    /**
     * Published before the planned release came: the results desk and the boards hear of the entries published with it
     */
    public function testPublishingTellsWhichResultsItReleased(): void
    {
        $this->scene->accept($this->scene->sent());
        $this->scene->roundRan(61);

        self::assertSame(
            ['participant_round:' . strtolower(OnlineRoundsFixture::ENTRY_ANONYMOUS)],
            $this->dispatch(new PublishRoundResults(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND)),
        );
        self::assertSame([], $this->dispatch(new PublishRoundResults(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND)));
    }

    public function testARoundThatPublishesItselfPushesTheResultsItReleased(): void
    {
        $this->scene->accept($this->scene->sent());
        $this->database->executeStatement("UPDATE online_round SET confirmation = 'automatic', publishes_itself = true WHERE round_id = :round", ['round' => AdvanceRunScene::ROUND]);
        // The last chance: whatever waits, it is published now
        $this->scene->roundRan(60 + 31);
        $message = new PublishOnlineRoundWhenDone(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $this->endsAtMs());
        $published = $this->dispatch($message, received: true);
        self::assertInstanceOf(OnlineRoundPublishedByItself::class, $published);
        $ref = 'participant_round:' . strtolower(OnlineRoundsFixture::ENTRY_ANONYMOUS);

        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);
        $hub->reset();
        self::getContainer()->get(OnlineRoundPublishedLiveUpdates::class)->onHandled(new WorkerMessageHandledEvent(new Envelope($message, [new HandledStamp($published, 'handler')]), 'async'));
        $entries = array_filter(array_map(static fn ($update): string => $update->getData(), $hub->getPublishedUpdates()), static fn (string $data): bool => str_contains($data, 'official_results.entries') && str_contains($data, $ref));
        self::assertCount(1, $entries);
    }

    private function pair(): void
    {
        $this->database->executeStatement("UPDATE competition_round SET category = 'duo', team_size = 2 WHERE id = :round", ['round' => AdvanceRunScene::ROUND]);
        $this->database->executeStatement('INSERT INTO competition_team (id, round_id, name) VALUES (:id, :round, :name)', ['id' => self::TEAM, 'round' => AdvanceRunScene::ROUND, 'name' => 'Two Corners']);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE id IN (:first, :second)', ['team' => self::TEAM, 'first' => OnlineRoundsFixture::ENTRY_ANONYMOUS, 'second' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $this->database->executeStatement('UPDATE competition_team SET online_captain_round_id = :captain WHERE id = :team', ['team' => self::TEAM, 'captain' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function pairsRun(): OnlineAdvanceRun
    {
        $run = $this->scene->sent(participantId: self::OLIVIA);
        self::assertSame(OnlineRoundsFixture::ENTRY_CONNECTED, $run->onlineEntry->entry->id->toString(), 'on the captain\'s row');

        return $run;
    }

    /**
     * The scene's pictures are made of letters; the profile wants one
     */
    private function aRealPhoto(OnlineAdvanceRun $run): void
    {
        $image = imagecreatetruecolor(400, 300);
        assert($image !== false);
        ob_start();
        imagejpeg($image, null, 85);
        $bytes = (string) ob_get_clean();
        $media = $this->database->fetchAssociative("SELECT id, object_key FROM online_entry_media WHERE advance_run_id = :run AND kind = 'button'", ['run' => $run->id->toString()]);
        self::assertIsArray($media);
        self::assertIsString($media['object_key']);
        self::getContainer()->get(FakeOnlineMediaStorage::class)->putContent(\SpeedPuzzling\Web\Value\OnlineMediaStore::Dedicated, $media['object_key'], $bytes);
    }

    private function endsAtMs(): int
    {
        $startsAt = $this->database->fetchOne('SELECT stopwatch_started_at FROM competition_round WHERE id = :id', ['id' => AdvanceRunScene::ROUND]);
        self::assertIsString($startsAt);

        return RoundClock::milliseconds(new \DateTimeImmutable($startsAt, self::getContainer()->get(ClockInterface::class)->now()->getTimezone())) + 60 * 60_000;
    }

    /**
     * @return list<string> the changed entries
     */
    private function released(null|object $message = null): array
    {
        $changed = $this->dispatch($message ?? new ReleaseAdvanceRuns(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND), received: true);
        self::assertIsArray($changed);

        return array_values(array_filter($changed, is_string(...)));
    }

    private function dispatch(object $message, bool $received = false): mixed
    {
        return self::getContainer()->get(MessageBusInterface::class)->dispatch($message, $received ? [new ReceivedStamp('async')] : [])->last(HandledStamp::class)?->getResult();
    }

    private function fresh(OnlineAdvanceRun $run): OnlineAdvanceRun
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(OnlineAdvanceRunRepository::class)->get($run->id->toString());
    }

    private function officialSeconds(string $entryId): null|int
    {
        $seconds = $this->database->fetchOne('SELECT result_seconds FROM competition_participant_round WHERE id = :id', ['id' => $entryId]);

        return is_int($seconds) ? $seconds : null;
    }

    /**
     * @param class-string $class
     * @return list<Envelope>
     */
    private function queued(string $class): array
    {
        return array_values(array_filter($this->queue()->getSent(), static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof $class));
    }

    private function queue(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
