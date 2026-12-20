<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Events\OfficialRoundResultsPublished;
use SpeedPuzzling\Web\EventSubscriber\OnlineAutoConfirmationsLiveUpdates;
use SpeedPuzzling\Web\EventSubscriber\OnlineRoundPublishedLiveUpdates;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Message\AnswerAdvanceFirstTry;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\PublishOnlineRoundWhenDone;
use SpeedPuzzling\Web\Message\PublishRoundResults;
use SpeedPuzzling\Web\Message\ReleaseAdvanceRuns;
use SpeedPuzzling\Web\Message\ResetRoundStopwatch;
use SpeedPuzzling\Web\Message\StopRoundStopwatch;
use SpeedPuzzling\Web\Message\WithdrawOnlineMediaConsent;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\OnlineRoundPublishedByItself;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunOnProfile;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunState;
use SpeedPuzzling\Web\Services\OnlineRounds\FakeOnlineMediaStorage;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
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

    /**
     * "Was this your first try?" answered with the recording: kept with it until the release, then it goes along to the
     * profile - and may be changed until it is there. Then the page says what the result says, and only the result changes it
     *
     * @param list<bool> $changes
     */
    #[DataProvider('firstTries')]
    public function testTheFirstTryGoesToTheProfileWithTheResult(null|bool $answer, array $changes, bool $onProfile): void
    {
        $this->fourHours();
        $run = $this->scene->sent(10_854, self::OLIVIA, $answer);
        $this->aRealPhoto($run);
        $run = $this->scene->accept($this->fresh($run));

        foreach ($changes as $change) {
            $this->dispatch(new AnswerAdvanceFirstTry(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, self::OLIVIA, $run->id->toString(), $change));
        }

        // Nobody reads it off the entry before the release
        self::assertNull($this->firstTryOfTheEntry());
        $this->released($this->over());
        self::assertSame($changes === [] ? $answer : end($changes), $this->firstTryOfTheEntry());
        $this->toProfile();
        self::assertSame([$onProfile], $this->onProfile('first_attempt'));
        self::assertSame(['says' => $onProfile ? 'first' : 'not_first', 'url' => '/en/result/' . $this->resultId()], $this->saidOnThePage());

        // A page that does not know yet: nothing changes, and nothing is said that is not so
        $answered = $this->firstTryOfTheEntry();
        $this->dispatch(new AnswerAdvanceFirstTry(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, self::OLIVIA, $run->id->toString(), !$onProfile));
        self::assertSame($answered, $this->firstTryOfTheEntry());
        $this->toProfile();
        self::assertSame([$onProfile], $this->onProfile('first_attempt'));
        self::assertSame([10_854], $this->onProfile());

        // Changed on the result itself, and deleted there: the page follows
        $this->database->executeStatement('UPDATE puzzle_solving_time SET first_attempt = :first WHERE id = :id', ['first' => $onProfile ? 'false' : 'true', 'id' => $this->resultId()]);
        self::assertSame($onProfile ? 'not_first' : 'first', $this->saidOnThePage()['says'] ?? null);
        $this->database->executeStatement('DELETE FROM puzzle_solving_time WHERE id = :id', ['id' => $this->resultId()]);
        self::assertSame(['says' => 'gone', 'url' => null], $this->saidOnThePage());
    }

    /**
     * Yes, but they have a first try of this puzzle: the result goes without it, and the page says why
     */
    public function testAFirstTryRecordedBeforeIsSaid(): void
    {
        $this->fourHours();
        $puzzle = $this->database->fetchOne('SELECT puzzle_id FROM competition_round_puzzle WHERE round_id = :round', ['round' => AdvanceRunScene::ROUND]);
        $this->database->executeStatement(
            'UPDATE puzzle_solving_time SET puzzle_id = :puzzle, first_attempt = true WHERE id = (SELECT id FROM puzzle_solving_time WHERE player_id = :player AND team IS NULL AND seconds_to_solve IS NOT NULL ORDER BY id LIMIT 1)',
            ['puzzle' => $puzzle, 'player' => PlayerFixture::PLAYER_REGULAR],
        );
        $run = $this->scene->sent(10_854, self::OLIVIA, true);
        $this->aRealPhoto($run);
        $this->scene->accept($this->fresh($run));
        self::assertNull($this->saidOnThePage(), 'accepted: the answer still counts');
        $this->released($this->over());
        self::assertNull($this->saidOnThePage(), 'official, not on the profile yet');
        $this->toProfile();
        self::assertSame([false], $this->onProfile('first_attempt'));
        self::assertSame(['says' => 'taken', 'url' => '/en/result/' . $this->resultId()], $this->saidOnThePage());
    }

    /**
     * Kept secret, the result waits in "Hidden for now" of their own profile; refused for good, nothing is there
     */
    public function testAHiddenOrRefusedResultIsSaidAsItIs(): void
    {
        $this->fourHours();
        $run = $this->scene->sent(10_854, self::OLIVIA, true);
        $this->aRealPhoto($run);
        $this->scene->accept($this->fresh($run));
        $this->released($this->over());
        $this->keptSecret();
        $this->toProfile();
        self::assertSame('hidden', $this->database->fetchOne('SELECT status FROM online_profile_result WHERE round_id = :round', ['round' => AdvanceRunScene::ROUND]));
        self::assertSame('first', $this->saidOnThePage()['says'] ?? null);
        self::assertStringEndsWith('#hidden-results', $this->saidOnThePage()['url'] ?? '');

        $this->database->executeStatement("UPDATE online_profile_result SET status = 'refused', reason = 'too_fast'");
        self::assertSame(['says' => 'refused', 'url' => null], $this->saidOnThePage());
        // Tried again at the reveal: the answer still counts
        $this->database->executeStatement("UPDATE online_profile_result SET reason = 'hidden_waiting'");
        self::assertNull($this->saidOnThePage());
    }

    /**
     * A pair's result is on one profile: the other one reads one neutral sentence, the same whatever became of it there - a
     * deleted or a hidden result, a first try recorded before are that player's own matters. A guest partner is told nothing.
     */
    public function testAPartnerIsToldNothingOfWhatBecameOfTheResult(): void
    {
        $this->fourHours();
        $this->pair();
        $run = $this->scene->sent(10_854, self::OLIVIA, true);
        $this->aRealPhoto($run);
        $this->scene->accept($this->fresh($run));
        $this->released($this->over());

        $this->toProfile();
        self::assertSame('first', $this->saidOnThePage()['says'] ?? null);
        self::assertNull($this->pageOfThePartner()['onProfile'] ?? null, 'a guest');

        $this->database->executeStatement(
            "UPDATE competition_participant SET player_id = :player, connected_via = 'organiser' WHERE id = :id",
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'id' => AdvanceRunScene::PERSON],
        );
        $partner = $this->pageOfThePartner();
        self::assertSame(['says' => 'teammates', 'url' => null], $partner['onProfile']);

        $same = function (string $state) use ($partner): void {
            self::assertSame($state, $this->saidOnThePage()['says'] ?? null);
            self::assertSame($partner, $this->pageOfThePartner(), $state);
        };
        $this->database->executeStatement('UPDATE puzzle_solving_time SET first_attempt = false WHERE id = :id', ['id' => $this->resultId()]);
        $same('not_first');
        $this->database->executeStatement("UPDATE online_profile_result SET reason = 'first_try_taken'");
        $same('taken');
        $this->database->executeStatement("UPDATE online_profile_result SET status = 'refused', reason = 'too_fast'");
        $same('refused');
        $this->database->executeStatement("UPDATE online_profile_result SET reason = 'hidden_waiting'");
        self::assertNull($this->saidOnThePage());
        self::assertSame($partner, $this->pageOfThePartner(), 'waits for the reveal');
        $this->database->executeStatement("UPDATE online_profile_result SET status = 'added', reason = NULL");
        $this->database->executeStatement('DELETE FROM puzzle_solving_time WHERE id = :id', ['id' => $this->resultId()]);
        $same('gone');

        // Their answer changes nothing of it
        $this->dispatch(new AnswerAdvanceFirstTry(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, AdvanceRunScene::PERSON, $run->id->toString(), false));
        self::assertTrue($this->firstTryOfTheEntry());

        // Taken off, and added once more while the puzzle is kept secret
        $this->database->executeStatement("UPDATE online_profile_result SET status = 'removed'");
        $this->keptSecret();
        $this->toProfile();
        self::assertSame('hidden', $this->database->fetchOne('SELECT status FROM online_profile_result WHERE round_id = :round', ['round' => AdvanceRunScene::ROUND]));
        $same('first');
    }

    /**
     * @return iterable<string, array{null|bool, list<bool>, bool}>
     */
    public static function firstTries(): iterable
    {
        yield 'yes' => [true, [], true];
        yield 'not answered: never assumed' => [null, [], false];
        yield 'answered later' => [null, [true], true];
        yield 'changed' => [true, [false], false];
    }

    /**
     * A recording that does not count has no answer - and another one's run is not theirs to answer for
     */
    public function testNoFirstTryOfARecordingThatDoesNotCount(): void
    {
        $answer = fn (OnlineAdvanceRun $run, string $participantId = self::OLIVIA): mixed => $this->dispatch(new AnswerAdvanceFirstTry(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $participantId, $run->id->toString(), true));
        $run = $this->scene->running(self::OLIVIA);

        try {
            $answer($run);
            self::fail('Nothing is sent yet.');
        } catch (OnlineAdvanceRefused $refused) {
            self::assertSame(OnlineAdvanceRefused::NOT_RUNNING, $refused->reason);
        }

        $this->scene->done($run, participantId: self::OLIVIA);
        $this->scene->pass(15);
        $run = $this->scene->send($run, participantId: self::OLIVIA);

        try {
            $answer($run, AdvanceRunScene::PERSON);
            self::fail('Not his recording.');
        } catch (OnlineAdvanceRunNotFound) {
        }

        $this->scene->refuse($run);
        $this->expectException(OnlineAdvanceRefused::class);
        $answer($run);
    }

    /**
     * A time the host corrected is a value they typed: nothing on the profile before the publishing, then the corrected one
     */
    public function testACorrectedTimeWaitsForThePublishing(): void
    {
        $this->fourHours();
        $run = $this->scene->sent(10_854, self::OLIVIA);
        $this->aRealPhoto($run);
        $this->scene->accept($this->fresh($run), seconds: 11_000);
        $this->released($this->over());
        self::assertSame(11_000, $this->officialSeconds(OnlineRoundsFixture::ENTRY_CONNECTED));
        $this->toProfile();
        self::assertSame([], $this->onProfile());

        $this->publish();
        $this->toProfile();
        $this->toProfile();
        self::assertSame([11_000], $this->onProfile());
    }

    /**
     * The host typed what was sent, or took the correction back before the release: the person's own time again
     */
    #[DataProvider('provideNoCorrections')]
    public function testACorrectionToWhatWasSentIsNone(bool $correctedBefore, null|int $typed): void
    {
        $this->fourHours();
        $run = $this->scene->sent(10_854, self::OLIVIA);
        $this->aRealPhoto($run);

        if ($correctedBefore) {
            $this->scene->accept($this->fresh($run), seconds: 11_000);
        }

        $this->scene->accept($this->fresh($run), seconds: $typed);
        $this->released($this->over());
        $this->toProfile();
        self::assertSame([10_854], $this->onProfile());
    }

    /**
     * @return iterable<string, array{bool, null|int}>
     */
    public static function provideNoCorrections(): iterable
    {
        yield 'typed as it was sent' => [false, 10_854];
        yield 'corrected, then accepted as sent' => [true, null];
    }

    /**
     * Not finished: the pieces as the person counted them (left over, so placed is worked out) go at once, a host's count waits
     */
    public function testPiecesGoAtOnceUnlessTheHostCountedThem(): void
    {
        $this->fourHours();
        $run = $this->unfinished(self::OLIVIA, left: 100);
        $this->scene->decide($this->fresh($run), accept: true, pieces: 2800);
        $this->released($this->over());
        $this->toProfile();
        self::assertSame([], $this->onProfile('pieces_placed'));

        // The same evening with the person's own count
        $this->database->executeStatement('UPDATE online_advance_run SET released_at = NULL WHERE id = :run', ['run' => $run->id->toString()]);
        $this->database->executeStatement('UPDATE competition_participant_round SET result_pieces_placed = NULL, result_entered_by_id = NULL, result_entered_at = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $this->scene->decide($this->fresh($run), accept: true);
        $this->released();
        $this->toProfile();
        self::assertCount(1, $this->onProfile('pieces_placed'));
    }

    public function testAPairsCorrectedTimeWaitsToo(): void
    {
        $this->fourHours();
        $this->pair();
        $run = $this->scene->sent(10_854, self::OLIVIA);
        $this->aRealPhoto($run);
        $this->scene->accept($this->fresh($run), seconds: 11_000);
        self::assertSame(['team:' . self::TEAM], $this->released($this->over()));
        $this->toProfile();
        self::assertSame([], $this->onProfile());

        $this->publish();
        $this->toProfile();
        self::assertSame([11_000], $this->onProfile());
    }

    /**
     * Consent withdrawn while the accepted run is held: the result stands and comes, the photo does not
     */
    public function testConsentWithdrawnWhileHeldReleasesTheResultWithoutThePhoto(): void
    {
        $this->fourHours();
        $run = $this->scene->sent(10_854, self::OLIVIA);
        $this->aRealPhoto($run);
        $this->scene->accept($this->fresh($run));
        $this->dispatch(new WithdrawOnlineMediaConsent(AdvanceRunScene::COMPETITION, self::OLIVIA));

        self::assertCount(1, $this->released($this->over()));
        self::assertSame(10_854, $this->officialSeconds(OnlineRoundsFixture::ENTRY_CONNECTED));
        $this->toProfile();
        self::assertSame([10_854], $this->onProfile());
        self::assertSame([null], $this->onProfile('finished_puzzle_photo'));
    }

    /**
     * A host refuses while the release is reading the runs: it looks again at each one before it writes
     */
    public function testARefusalWhileTheReleaseReadsTheRunsIsNotReleased(): void
    {
        $run = $this->scene->accept($this->scene->sent());
        $this->scene->roundRan(61);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();

        // Committed by the host's request right after the release read the run as accepted
        $refusal = new class ($this->database, $run->id->toString()) {
            public int $times = 0;

            public function __construct(
                private readonly Connection $database,
                private readonly string $runId,
            ) {
            }

            public function postLoad(PostLoadEventArgs $event): void
            {
                if ($event->getObject() instanceof OnlineAdvanceRun && $this->times++ === 0) {
                    $this->database->executeStatement("UPDATE online_advance_run SET status = 'refused', accepted_seconds = NULL WHERE id = :run", ['run' => $this->runId]);
                }
            }
        };
        $entityManager->getEventManager()->addEventListener([Events::postLoad], $refusal);

        try {
            self::assertSame([], $this->released());
        } finally {
            $entityManager->getEventManager()->removeEventListener([Events::postLoad], $refusal);
        }

        self::assertGreaterThan(0, $refusal->times);
        self::assertNull($this->officialSeconds(OnlineRoundsFixture::ENTRY_ANONYMOUS));
        self::assertSame(['refused', null], $this->database->fetchNumeric('SELECT status, released_at FROM online_advance_run WHERE id = :run', ['run' => $run->id->toString()]));
    }

    /**
     * The release commits while a host's decision has already read the run: the decision looks again and changes nothing
     */
    public function testADecisionMadeWhileTheReleaseCommitsChangesNothing(): void
    {
        $run = $this->fresh($this->scene->accept($this->scene->sent()));
        $accepted = $run->acceptedSeconds;
        self::assertNotNull($accepted);
        $this->database->executeStatement('UPDATE online_advance_run SET released_at = ' . TestClock::SQL_NOW . ' WHERE id = :run', ['run' => $run->id->toString()]);
        self::assertTrue($run->isHeld(), 'read before the release');

        try {
            $this->scene->refuse($run);
            self::fail('the release was first');
        } catch (OnlineAdvanceRefused $refusal) {
            self::assertSame(OnlineAdvanceRefused::NOT_DECIDABLE, $refusal->reason);
        }

        self::assertSame(['accepted', $accepted, true], $this->database->fetchNumeric('SELECT status, accepted_seconds, released_at IS NOT NULL FROM online_advance_run WHERE id = :run', ['run' => $run->id->toString()]));
    }

    /**
     * The captain holds the team's entry; their account is gone (a self-joined row is emptied), the partner's result is not
     */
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

    /**
     * The board is one shared answer: whoever read it a moment before the release reads the result after it, and is told to
     */
    public function testTheLiveBoardIsReadAgainAfterARelease(): void
    {
        $this->scene->accept($this->scene->sent());
        $message = $this->over();
        $onBoard = static function (): bool {
            $rows = self::getContainer()->get(OnlineBoard::class)->of(AdvanceRunScene::ROUND)['rows'] ?? [];

            return in_array(strtolower(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS), array_merge(...array_column($rows, 'ids')), true);
        };
        self::assertFalse($onBoard());
        $refs = $this->released($message);
        self::assertCount(1, $refs);

        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);
        $hub->reset();
        self::getContainer()->get(OnlineAutoConfirmationsLiveUpdates::class)->onHandled(new WorkerMessageHandledEvent(new Envelope($message, [new HandledStamp($refs, 'handler')]), 'async'));
        self::assertTrue($onBoard());
        self::assertNotSame([], array_filter($hub->getPublishedUpdates(), static fn ($update): bool => str_contains($update->getData(), 'online.board')));
    }

    /**
     * A 3000-piece puzzle: four hours, so the times are plausible ones
     */
    private function fourHours(): void
    {
        $this->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => AdvanceRunScene::COMPETITION]);
        $this->database->executeStatement('UPDATE competition_round SET minutes_limit = 240 WHERE id = :id', ['id' => AdvanceRunScene::ROUND]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    /**
     * The round ran and is over, what happened before is forgotten - the release it planned
     */
    private function over(): ReleaseAdvanceRuns
    {
        $this->scene->roundRan(250);
        $this->queue()->reset();

        return new ReleaseAdvanceRuns(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND);
    }

    /**
     * Published, and the worker told everybody who waited for it
     */
    private function publish(): void
    {
        $this->queue()->reset();
        $this->dispatch(new PublishRoundResults(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND));
        $published = $this->queued(OfficialRoundResultsPublished::class);
        self::assertCount(1, $published);
        $this->dispatch($published[0]->getMessage(), received: true);
        self::assertNotEmpty($this->queued(AddOnlineResultToProfile::class), 'what waited for the publishing goes now');
    }

    private function toProfile(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->dispatch(new AddOnlineResultToProfile(AdvanceRunScene::ROUND, self::OLIVIA), received: true);
    }

    /**
     * @return list<mixed> the column of every result of the round on the player's profile
     */
    private function onProfile(string $column = 'seconds_to_solve'): array
    {
        return $this->database->fetchFirstColumn(
            'SELECT ' . $column . ' FROM puzzle_solving_time WHERE player_id = :player AND competition_round_id = :round',
            ['player' => PlayerFixture::PLAYER_REGULAR, 'round' => AdvanceRunScene::ROUND],
        );
    }

    private function resultId(): string
    {
        $id = $this->database->fetchOne('SELECT time_id FROM online_profile_result WHERE round_id = :round', ['round' => AdvanceRunScene::ROUND]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * @return null|array{says: string, url: null|string}
     */
    private function saidOnThePage(): null|array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $participant = $entityManager->find(CompetitionParticipant::class, self::OLIVIA);
        $run = self::getContainer()->get(OnlineAdvanceRunRepository::class)->ofRoundEntry(OnlineRoundsFixture::ENTRY_CONNECTED)[0] ?? null;
        self::assertNotNull($participant);
        self::assertNotNull($run);

        return self::getContainer()->get(AdvanceRunOnProfile::class)->of($run, $participant);
    }

    /**
     * The run as the partner's page gets it
     *
     * @return array<array-key, mixed>
     */
    private function pageOfThePartner(): array
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $participant = $entityManager->find(CompetitionParticipant::class, AdvanceRunScene::PERSON);
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(AdvanceRunScene::ROUND);
        self::assertNotNull($participant);
        self::assertNotNull($onlineRound);
        $run = self::getContainer()->get(AdvanceRunState::class)->of($onlineRound, $participant)['run'];
        self::assertIsArray($run);

        return $run;
    }

    private function keptSecret(): void
    {
        $this->database->executeStatement('UPDATE puzzle SET hide_until = :at WHERE id = (SELECT puzzle_id FROM competition_round_puzzle WHERE round_id = :round)', ['at' => self::getContainer()->get(ClockInterface::class)->now()->modify('+3 days')->format('Y-m-d H:i:s'), 'round' => AdvanceRunScene::ROUND]);
        $this->database->executeStatement('UPDATE competition_round_puzzle SET hides_everywhere = true WHERE round_id = :round', ['round' => AdvanceRunScene::ROUND]);
    }

    private function firstTryOfTheEntry(): mixed
    {
        return $this->database->fetchOne('SELECT result_first_try FROM online_entry WHERE entry_id = :entry', ['entry' => OnlineRoundsFixture::ENTRY_CONNECTED]);
    }

    private function unfinished(string $participantId, int $left): OnlineAdvanceRun
    {
        $run = $this->scene->running($participantId);
        $this->scene->pass(240 * 60 + 30);
        $this->scene->event($run, 'timeup.pieces', data: ['pieces' => $left, 'measure' => 'left'], participantId: $participantId);

        return $this->scene->send($run, participantId: $participantId);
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
