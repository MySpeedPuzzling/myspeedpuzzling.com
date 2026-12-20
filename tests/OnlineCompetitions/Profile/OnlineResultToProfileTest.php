<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions\Profile;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Events\OfficialRoundResultsPublished;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Message\AnswerOnlineResultWindow;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineFinish;
use SpeedPuzzling\Web\Message\ChangeOnlineResultToProfile;
use SpeedPuzzling\Web\Message\ConfirmOnlineResult;
use SpeedPuzzling\Web\Message\PublishRoundResults;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\Message\ReleaseHiddenResult;
use SpeedPuzzling\Web\Message\SaveHiddenResult;
use SpeedPuzzling\Web\Message\SetResultPhotosPublic;
use SpeedPuzzling\Web\Query\GetOnlineProfileFacts;
use SpeedPuzzling\Web\Repository\OnlineProfileResultRepository;
use SpeedPuzzling\Web\Results\RecordedRoundResults;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\FakeOnlineMediaStorage;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineProfileWindow;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineResultPhotos;
use SpeedPuzzling\Web\Services\ResultPhotos\ResultPhotosVisibility;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OnlineCompetitions\PairsAndTeams\OnlineTeamSeeding;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\HiddenResultKind;
use SpeedPuzzling\Web\Value\HiddenResultPayload;
use SpeedPuzzling\Web\Value\HiddenUntil;
use SpeedPuzzling\Web\Value\OnlineAutoConfirmTiming;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineConfirmedSource;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\OnlineProfileResultStatus;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryRef;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundResultChange;
use SpeedPuzzling\Web\Value\RoundResultChangeStatus;
use SpeedPuzzling\Web\Value\RoundResultField;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * An online round's official result goes to the player's profile by itself (docs/features/online-competitions/
 * venue-parts.md §1 "The result goes to the profile"): only with the person's switch on, never for a guest or a draft,
 * hidden while the organiser keeps the puzzle secret, never a first try unless answered, once only, following a
 * correction while untouched, and a pair's partner filled in as the round page would.
 */
final class OnlineResultToProfileTest extends KernelTestCase
{
    use OnlineReviewSeeding;
    use OnlineTeamSeeding {
        OnlineReviewSeeding::phoneEvent insteadof OnlineTeamSeeding;
    }

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string OLIVIA_PLAYER = PlayerFixture::PLAYER_REGULAR;

    private const int OWN_SECONDS = 10854;

    private Connection $connection;
    private int $ownMomentMs = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->transport()->reset();
    }

    public function testAnAutomaticResultIsQueuedAndBecomesAnOrdinaryResultOfTheRound(): void
    {
        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        // A 3000-piece puzzle: four hours, so the time is a plausible one (SuspiciousPpm)
        $this->connection->executeStatement('UPDATE competition_round SET minutes_limit = 240 WHERE id = :id', ['id' => self::ROUND]);
        $startMs = $this->startOnlineRound(4 * 3600);
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        assert($onlineRound !== null);
        $onlineRound->changeTimingMode(OnlineCameraMode::None, OnlineConfirmation::Automatic);
        $this->entityManager()->flush();
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 10_854_000, $startMs + 10_854_300);
        $this->entityManager()->clear();

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        $queued = $this->queuedProfileMessages();
        self::assertCount(1, $queued, 'the confirmation queues the profile after its commit');
        self::assertSame(strtolower(self::OLIVIA), strtolower($queued[0]->participantId));

        $this->handle($queued[0]);
        $times = $this->timesOf(self::OLIVIA_PLAYER);
        self::assertCount(1, $times);
        self::assertSame(10854, $times[0]['seconds_to_solve']);
        self::assertSame('online_round', $times[0]['created_via']);
        self::assertSame(strtolower(self::ROUND), $times[0]['competition_round_id']);
        self::assertFalse($times[0]['first_attempt'], 'a first try is never preselected');
        self::assertSame(OnlineProfileResultStatus::Added, $this->link()?->status);

        // Again (a resend, the publish catch-up): nothing twice
        $this->profile(self::OLIVIA);
        self::assertCount(1, $this->timesOf(self::OLIVIA_PLAYER));
    }

    public function testANeverAnsweredSwitchCountsAsOnButNothingWithItOffForAGuestOrWhileTheEventIsADraft(): void
    {
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10800));
        $this->officialResult(OnlineRoundsFixture::ENTRY_ANONYMOUS, RoundEntryResult::finished(11000));
        // She never opened the page: the switch was never answered
        $this->connection->executeStatement('UPDATE competition_participant SET online_result_to_profile = NULL WHERE id = :id', ['id' => self::OLIVIA]);

        // Draft: nothing yet
        $this->profile(self::OLIVIA);
        self::assertSame([], $this->timesOf(self::OLIVIA_PLAYER));

        // Public: a never answered switch counts as on (Jan, 2026-12-18)
        $this->publishEvent();
        $this->profile(self::OLIVIA);
        self::assertCount(1, $this->timesOf(self::OLIVIA_PLAYER), 'a proven player who never opened the page gets the result');
        self::assertSame(OnlineProfileResultStatus::Added, $this->link()?->status);

        // Off: taken off, and nothing comes back while it is off
        $this->bus()->dispatch(new ChangeOnlineResultToProfile(self::COMPETITION, self::OLIVIA, false));
        $this->entityManager()->clear();
        $this->handle($this->queuedProfileMessages()[0]);
        $this->profile(self::OLIVIA);
        self::assertSame([], $this->timesOf(self::OLIVIA_PLAYER));

        // A guest (no account), whatever the switch: nothing, nothing recorded for the guest's entry
        $this->profile(self::ARTHUR);
        $this->switchOn(self::ARTHUR);
        $this->profile(self::ARTHUR);
        self::assertSame(0, self::number($this->connection->fetchOne(
            'SELECT COUNT(*) FROM online_profile_result WHERE entry_ref = :ref',
            ['ref' => 'participant_round:' . strtolower(OnlineRoundsFixture::ENTRY_ANONYMOUS)],
        )));

        // On again through the switch: it follows at once
        $this->bus()->dispatch(new ChangeOnlineResultToProfile(self::COMPETITION, self::OLIVIA, true));
        $this->entityManager()->clear();
        $queued = $this->queuedProfileMessages();
        self::assertNotEmpty($queued);
        $this->handle($queued[0]);
        self::assertCount(1, $this->timesOf(self::OLIVIA_PLAYER));
    }

    public function testADeskEnteredResultIsAddedForAPlayerWhoNeverOpenedThePage(): void
    {
        $this->publishEvent();
        $this->connection->executeStatement('UPDATE competition_participant SET online_result_to_profile = NULL WHERE id = :id', ['id' => self::OLIVIA]);
        $this->bus()->dispatch(new PublishRoundResults(self::COMPETITION, self::ROUND));
        $this->entityManager()->clear();
        $this->transport()->reset();

        self::assertNotFalse($this->connection->fetchOne('SELECT 1 FROM competition_round WHERE id = :id AND results_published_at IS NOT NULL', ['id' => self::ROUND]));

        // The host types her time at the desk on the published results
        $recorded = $this->bus()->dispatch(new RecordRoundResults(
            competitionId: self::COMPETITION,
            roundId: self::ROUND,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            changes: [RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: RoundEntryRef::participantRound(OnlineRoundsFixture::ENTRY_CONNECTED),
                field: RoundResultField::Result,
                from: RoundEntryResult::none(),
                to: RoundEntryResult::finished(10800),
            )],
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(RecordedRoundResults::class, $recorded);
        self::assertSame(RoundResultChangeStatus::Applied, $recorded->outcomes[0]->status);
        $this->entityManager()->clear();
        $published = array_values(array_filter(
            array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $this->transport()->getSent()),
            static fn (object $message): bool => $message instanceof OfficialRoundResultsPublished,
        ));
        self::assertCount(1, $published, 'a finished result on published results is news');
        $this->transport()->reset();
        $this->handle($published[0]);

        $queued = array_values(array_filter(
            $this->queuedProfileMessages(),
            static fn (AddOnlineResultToProfile $message): bool => strtolower($message->participantId) === strtolower(self::OLIVIA),
        ));
        self::assertCount(1, $queued, 'the desk\'s result queues the profile');
        $this->handle($queued[0]);

        $times = $this->timesOf(self::OLIVIA_PLAYER);
        self::assertCount(1, $times);
        self::assertSame(10800, $times[0]['seconds_to_solve']);
    }

    /**
     * A host removes the recorded time at the desk: it goes from the profile, too - at once, also from published results
     */
    #[DataProvider('deskRemovals')]
    public function testAResultRemovedAtTheDeskLeavesTheProfile(bool $published, RoundEntryResult $to): void
    {
        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10800));
        $this->profile(self::OLIVIA);
        self::assertCount(1, $this->timesOf(self::OLIVIA_PLAYER));

        if ($published) {
            $this->bus()->dispatch(new PublishRoundResults(self::COMPETITION, self::ROUND));
            $this->entityManager()->clear();
        }

        $this->transport()->reset();
        $this->atTheDesk(RoundEntryResult::finished(10800), $to);
        $queued = $this->queuedProfileMessages();
        self::assertCount(1, $queued);
        $this->handle($queued[0]);
        self::assertSame([], $this->timesOf(self::OLIVIA_PLAYER));
        self::assertSame(OnlineProfileResultStatus::Removed, $this->link()?->status);
    }

    /**
     * @return iterable<string, array{bool, RoundEntryResult}>
     */
    public static function deskRemovals(): iterable
    {
        yield 'before the publishing' => [false, RoundEntryResult::none()];
        yield 'published results' => [true, RoundEntryResult::none()];
        yield 'published, did not start' => [true, RoundEntryResult::didNotStart()];
    }

    /**
     * A result typed at the desk is not told to anybody before the results are published - not a corrected one either, and
     * whoever asks (the window's answer, the switch, a message queued before)
     */
    public function testAResultTypedAtTheDeskWaitsForThePublishing(): void
    {
        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        $this->atTheDesk(RoundEntryResult::none(), RoundEntryResult::finished(10800));
        $this->atTheDesk(RoundEntryResult::finished(10800), RoundEntryResult::none());
        $this->atTheDesk(RoundEntryResult::none(), RoundEntryResult::finished(10800));
        $this->atTheDesk(RoundEntryResult::finished(10800), RoundEntryResult::finished(10860));
        self::assertSame([], $this->queuedProfileMessages(), 'nothing of theirs is on a profile: nobody is asked');
        $this->bus()->dispatch(new AnswerOnlineResultWindow(self::COMPETITION, self::ROUND, self::OLIVIA, firstTry: true, keepPhoto: null, photoPublic: null));
        $this->entityManager()->clear();
        $this->handleQueued();
        $this->profile(self::OLIVIA);
        self::assertSame([], $this->timesOf(self::OLIVIA_PLAYER));
        self::assertNull($this->link());

        $this->publishResults();
        self::assertSame([10860], array_column($this->timesOf(self::OLIVIA_PLAYER), 'seconds_to_solve'));
    }

    /**
     * The own time is on the profile, a host types another one over it: it stays until the publishing, which corrects it -
     * the answers to the window still reach the own one, and a removal takes it off at once
     */
    public function testAHostsTimeOverTheOwnOneReachesTheProfileWithThePublishing(): void
    {
        $this->ownTimeOnTheProfile();
        $own = $this->timesOf(self::OLIVIA_PLAYER)[0];
        $this->atTheDesk(RoundEntryResult::finished(self::OWN_SECONDS), RoundEntryResult::finished(10900));
        $this->handleQueued();
        $this->profile(self::OLIVIA);
        self::assertSame([[$own['id'], self::OWN_SECONDS]], $this->idsAndSeconds());

        $this->bus()->dispatch(new AnswerOnlineResultWindow(self::COMPETITION, self::ROUND, self::OLIVIA, firstTry: true, keepPhoto: null, photoPublic: null));
        $this->entityManager()->clear();
        $this->handleQueued();
        self::assertSame([[$own['id'], self::OWN_SECONDS]], $this->idsAndSeconds());
        self::assertTrue($this->timesOf(self::OLIVIA_PLAYER)[0]['first_attempt']);

        $this->publishResults();
        self::assertSame([10900], array_column($this->timesOf(self::OLIVIA_PLAYER), 'seconds_to_solve'));

        // Published: every change follows at once
        $this->atTheDesk(RoundEntryResult::finished(10900), RoundEntryResult::finished(10950));
        $this->handleQueued();
        self::assertSame([10950], array_column($this->timesOf(self::OLIVIA_PLAYER), 'seconds_to_solve'));
        $this->atTheDesk(RoundEntryResult::finished(10950), RoundEntryResult::unfinished(2500));
        $this->handleQueued();
        self::assertSame([null], array_column($this->timesOf(self::OLIVIA_PLAYER), 'seconds_to_solve'));
    }

    /**
     * What a host confirms in the review is the puzzler's own finish (or their pieces): on the profile at once, as before
     */
    #[DataProvider('reviewConfirmations')]
    public function testAResultConfirmedInTheReviewDoesNotWaitForThePublishing(null|int $pieces): void
    {
        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        $this->automaticRound(OnlineConfirmation::Review);

        if ($pieces !== null) {
            $this->endOnlineRound();
        }

        $this->bus()->dispatch(new ConfirmOnlineResult(
            self::COMPETITION,
            self::ROUND,
            self::OLIVIA,
            $pieces === null ? $this->ownMomentMs : null,
            $pieces === null ? OnlineConfirmedSource::Button : OnlineConfirmedSource::Reviewer,
            $pieces,
            PlayerFixture::PLAYER_ADMIN,
            RoundEntryResult::none(),
        ));
        $this->entityManager()->clear();
        $this->handleQueued();
        self::assertSame([$pieces === null ? self::OWN_SECONDS : null], array_column($this->timesOf(self::OLIVIA_PLAYER), 'seconds_to_solve'));
    }

    /**
     * @return iterable<string, array{null|int}>
     */
    public static function reviewConfirmations(): iterable
    {
        yield 'a finish' => [null];
        yield 'the pieces' => [2500];
    }

    /**
     * A host's other time taken back: the own one is recorded again half a minute later. The result on the profile is the
     * same one all along - its photo, reactions and place in the feed stay, nobody is told twice
     */
    #[DataProvider('takeBacks')]
    public function testTheOwnTimeComingBackKeepsItsResultOnTheProfile(int $times): void
    {
        $this->ownTimeOnTheProfile();
        $own = $this->timesOf(self::OLIVIA_PLAYER)[0];
        $from = RoundEntryResult::finished(self::OWN_SECONDS);

        for ($i = 0; $i < $times; $i++) {
            $this->atTheDesk($from, RoundEntryResult::finished(10900 + $i));
            $this->atTheDesk(RoundEntryResult::finished(10900 + $i), RoundEntryResult::none());
            $from = RoundEntryResult::none();
        }

        // Whoever asks before the own time is back: nothing goes, it is asked again after the confirmation
        $this->transport()->reset();
        $this->profile(self::OLIVIA);
        self::assertSame([[$own['id'], self::OWN_SECONDS]], $this->idsAndSeconds());
        $later = $this->transport()->getSent();
        self::assertCount(1, $later);
        self::assertInstanceOf(AddOnlineResultToProfile::class, $later[0]->getMessage());
        self::assertGreaterThan(OnlineAutoConfirmTiming::DELAY_MS, $later[0]->last(DelayStamp::class)?->getDelay());

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        $this->transport()->reset();

        // The delayed message, twice
        $this->profile(self::OLIVIA);
        $this->profile(self::OLIVIA);
        self::assertSame([[$own['id'], self::OWN_SECONDS]], $this->idsAndSeconds());
        self::assertSame([], $this->queuedProfileMessages());
        self::assertSame(0, self::number($this->connection->fetchOne('SELECT COUNT(*) FROM solving_time_graveyard WHERE solving_time_id = :id', ['id' => $own['id']])));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function takeBacks(): iterable
    {
        yield 'once' => [1];
        yield 'twice in a row' => [2];
    }

    /**
     * The own time does not come back: the result goes from the profile - never left there for good, never waited for twice
     */
    #[DataProvider('reasonsTheOwnTimeStaysAway')]
    public function testAnOwnTimeThatDoesNotComeBackLeavesTheProfile(string $why): void
    {
        $this->ownTimeOnTheProfile();
        $this->atTheDesk(RoundEntryResult::finished(self::OWN_SECONDS), RoundEntryResult::finished(10900));
        $this->atTheDesk(RoundEntryResult::finished(10900), RoundEntryResult::none());

        if ($why === 'published') {
            $this->publishResults();
            self::assertSame([], $this->timesOf(self::OLIVIA_PLAYER), 'published without a result: at once');
        } elseif ($why === 'review') {
            $this->changeConfirmation(OnlineConfirmation::Review);
        }

        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));

        if ($why === 'refused') {
            // Taken back in the meantime: nothing to record
            $this->connection->executeStatement('UPDATE competition_participant_round SET result_seconds = NULL, result_entered_by_id = :host WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED, 'host' => PlayerFixture::PLAYER_WITH_STRIPE]);
            $this->connection->executeStatement("UPDATE online_entry SET review_status = 'pending', auto_confirmed_at = NULL, confirmed_moment_ms = NULL WHERE entry_id = :id", ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        }

        // A few seconds past the confirmation
        $this->connection->executeStatement(
            'UPDATE competition_participant_round SET result_entered_at = :at WHERE id = :id',
            ['at' => TestClock::now()->modify('-36 seconds')->format('Y-m-d H:i:s'), 'id' => OnlineRoundsFixture::ENTRY_CONNECTED],
        );
        $this->entityManager()->clear();
        $this->transport()->reset();
        $this->profile(self::OLIVIA);
        self::assertSame([], $this->timesOf(self::OLIVIA_PLAYER));
        self::assertSame([], $this->queuedProfileMessages(), 'never asked for over and over');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function reasonsTheOwnTimeStaysAway(): iterable
    {
        yield 'the confirmation was refused' => ['refused'];
        yield 'the round went to the review' => ['review'];
        yield 'the results were published in between' => ['published'];
    }

    public function testACommentWrittenByHandKeepsTheResultFromACorrectionAndATakeBack(): void
    {
        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10800));
        $this->profile(self::OLIVIA);
        $added = $this->timesOf(self::OLIVIA_PLAYER)[0];

        $this->connection->executeStatement('UPDATE puzzle_solving_time SET comment = :comment WHERE id = :id', ['comment' => 'My best day', 'id' => $added['id']]);
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10805));
        $this->profile(self::OLIVIA);
        $kept = $this->timesOf(self::OLIVIA_PLAYER);
        self::assertCount(1, $kept);
        self::assertSame([$added['id'], 10800, 'My best day'], [$kept[0]['id'], $kept[0]['seconds_to_solve'], $kept[0]['comment']]);

        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::none());
        $this->profile(self::OLIVIA);
        self::assertCount(1, $this->timesOf(self::OLIVIA_PLAYER), 'a touched result never goes');
    }

    public function testACoPuzzlerAddedByHandStaysWhenFirstTryIsAnswered(): void
    {
        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10800));
        $this->profile(self::OLIVIA);
        $added = $this->timesOf(self::OLIVIA_PLAYER)[0];

        $puzzler = static fn (null|string $id, null|string $name): array => ['player_id' => $id, 'player_name' => $name, 'player_code' => null, 'player_country' => null, 'is_private' => false];
        $this->connection->executeStatement('UPDATE puzzle_solving_time SET team = :team, puzzlers_count = 2 WHERE id = :id', [
            'team' => json_encode(['team_id' => null, 'puzzlers' => [$puzzler(strtolower(self::OLIVIA_PLAYER), null), $puzzler(null, 'Gina Guest')]], JSON_THROW_ON_ERROR),
            'id' => $added['id'],
        ]);

        $this->bus()->dispatch(new AnswerOnlineResultWindow(self::COMPETITION, self::ROUND, self::OLIVIA, firstTry: true, keepPhoto: null, photoPublic: null));
        $this->entityManager()->clear();
        $this->handle($this->queuedProfileMessages()[0]);

        $after = $this->timesOf(self::OLIVIA_PLAYER)[0];
        self::assertSame($added['id'], $after['id']);
        self::assertIsString($after['team'], 'the team typed by hand stays');
        self::assertStringContainsString('Gina Guest', $after['team']);
        self::assertFalse($after['first_attempt'], 'a touched result is left alone');
    }

    public function testATeammateIsNamedNotLinkedWhileABlockStandsEitherWay(): void
    {
        foreach ([[PlayerFixture::PLAYER_WITH_FAVORITES, PlayerFixture::PLAYER_REGULAR], [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_FAVORITES]] as $index => [$blocker, $blocked]) {
            $team = $this->seedTeam(RoundCategory::Duo, ['Olivia Duo', 'Mike Duo']);
            $this->connection->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => $team['competitionId']]);
            [$olivia, $mike] = $team['members'];
            $this->linkMember($olivia['participantId'], PlayerFixture::PLAYER_REGULAR);
            $this->linkMember($mike['participantId'], PlayerFixture::PLAYER_WITH_FAVORITES);
            $this->switchOn($olivia['participantId']);
            $this->switchOn($mike['participantId']);
            $this->connection->executeStatement(
                'INSERT INTO user_block (id, blocked_at, blocker_id, blocked_id) VALUES (:id, ' . TestClock::SQL_NOW . ', :blocker, :blocked)',
                ['id' => Uuid::uuid7()->toString(), 'blocker' => $blocker, 'blocked' => $blocked],
            );

            $teamEntity = $this->entityManager()->find(CompetitionTeam::class, $team['teamId']);
            assert($teamEntity instanceof CompetitionTeam);
            $teamEntity->recordResult(RoundEntryResult::finished(1500 + $index), null, TestClock::now());
            $this->entityManager()->flush();
            $this->entityManager()->clear();

            $this->handle(new AddOnlineResultToProfile($team['roundId'], $olivia['participantId']));

            $saved = $this->connection->fetchOne('SELECT team FROM puzzle_solving_time WHERE competition_round_id = :round AND player_id = :player', ['round' => $team['roundId'], 'player' => PlayerFixture::PLAYER_REGULAR]);
            self::assertIsString($saved, 'the pair\'s result is added');
            self::assertStringNotContainsString(strtolower(PlayerFixture::PLAYER_WITH_FAVORITES), $saved, 'never linked across a block');
            self::assertStringContainsString('Mike Duo', $saved, 'the name on the list instead');

            $this->connection->executeStatement('DELETE FROM user_block WHERE blocker_id = :blocker AND blocked_id = :blocked', ['blocker' => $blocker, 'blocked' => $blocked]);
        }
    }

    public function testAWaitingFirstTryOfTheSecretPuzzleIsTriedAgainAtTheReveal(): void
    {
        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        $now = TestClock::now();
        // She keeps a first try of this very puzzle hidden already
        $this->bus()->dispatch(new SaveHiddenResult(
            hiddenResultId: Uuid::uuid7(),
            playerId: self::OLIVIA_PLAYER,
            puzzleId: PuzzleFixture::PUZZLE_3000,
            hiddenUntil: HiddenUntil::at($now->modify('+5 days'), 'UTC', $now),
            payload: new HiddenResultPayload(kind: HiddenResultKind::Finished, time: '3:10:00', comment: null, groupPlayers: [], finishedAt: $now->modify('-1 day'), firstAttempt: true),
        ));
        $revealsAt = $now->modify('+3 days');
        $this->connection->executeStatement('UPDATE puzzle SET hide_until = :at WHERE id = :id', ['at' => $revealsAt->format('Y-m-d H:i:s'), 'id' => PuzzleFixture::PUZZLE_3000]);
        $this->connection->executeStatement('UPDATE competition_round_puzzle SET hides_everywhere = true WHERE round_id = :round', ['round' => self::ROUND]);
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10800));
        $this->connection->executeStatement('UPDATE online_entry SET result_first_try = true WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $this->transport()->reset();

        $this->profile(self::OLIVIA);

        self::assertSame([OnlineProfileResultStatus::Refused, 'hidden_waiting'], [$this->link()?->status, $this->link()?->reason], 'not final - tried again');
        $retries = array_values(array_filter(
            $this->transport()->getSent(),
            static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof AddOnlineResultToProfile && $envelope->last(DelayStamp::class) !== null,
        ));
        self::assertCount(1, $retries, 'once more at the reveal');
        $delay = $retries[0]->last(DelayStamp::class)?->getDelay() ?? 0;
        self::assertGreaterThanOrEqual(3 * 86400 * 1000 - 60_000, $delay);
        self::assertLessThanOrEqual(3 * 86400 * 1000 + 120_000, $delay);

        // The reveal has passed: the retry adds it
        $this->connection->executeStatement('UPDATE puzzle SET hide_until = NULL WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_3000]);
        $this->connection->executeStatement('UPDATE competition_round_puzzle SET hides_everywhere = false WHERE round_id = :round', ['round' => self::ROUND]);
        $retry = $retries[0]->getMessage();
        assert($retry instanceof AddOnlineResultToProfile);
        $this->handle($retry);
        self::assertCount(1, $this->timesOf(self::OLIVIA_PLAYER));
        self::assertSame(OnlineProfileResultStatus::Added, $this->link()?->status);
    }

    public function testAResultAddedBeforeACrashIsAdoptedAndFollowed(): void
    {
        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10800));
        $this->profile(self::OLIVIA);
        $added = $this->timesOf(self::OLIVIA_PLAYER)[0];

        // The record never made it (a crash between the add and its record)
        $this->connection->executeStatement('DELETE FROM online_profile_result');
        $this->profile(self::OLIVIA);
        self::assertSame([OnlineProfileResultStatus::Added, $added['id']], [$this->link()?->status, $this->link()?->timeId->toString()]);

        // Ours again: it follows a correction
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10805));
        $this->profile(self::OLIVIA);
        $corrected = $this->timesOf(self::OLIVIA_PLAYER);
        self::assertCount(1, $corrected);
        self::assertSame(10805, $corrected[0]['seconds_to_solve']);
    }

    public function testTheProofForASecretPuzzleNeedsAGoingRowProvenToBeThePlayers(): void
    {
        $facts = self::getContainer()->get(GetOnlineProfileFacts::class);
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10800));
        self::assertTrue($facts->hasConfirmedOnlineResult(self::OLIVIA_PLAYER, self::ROUND, PuzzleFixture::PUZZLE_3000));

        // A name merely picked ("This is me") proves nothing
        $this->connection->executeStatement("UPDATE competition_participant SET connected_via = 'claim', online_link_confirmed_at = NULL WHERE id = :id", ['id' => self::OLIVIA]);
        self::assertFalse($facts->hasConfirmedOnlineResult(self::OLIVIA_PLAYER, self::ROUND, PuzzleFixture::PUZZLE_3000));

        // On the waitlist: not going
        $this->connection->executeStatement("UPDATE competition_participant SET connected_via = 'online_link', registration_status = 'waitlisted' WHERE id = :id", ['id' => self::OLIVIA]);
        self::assertFalse($facts->hasConfirmedOnlineResult(self::OLIVIA_PLAYER, self::ROUND, PuzzleFixture::PUZZLE_3000));
    }

    public function testASecretPuzzleIsSavedHiddenUntilItsReveal(): void
    {
        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        $revealsAt = TestClock::now()->modify('+3 days');
        $this->connection->executeStatement('UPDATE puzzle SET hide_until = :at WHERE id = :id', [
            'at' => $revealsAt->format('Y-m-d H:i:s'),
            'id' => PuzzleFixture::PUZZLE_3000,
        ]);
        $this->connection->executeStatement('UPDATE competition_round_puzzle SET hides_everywhere = true WHERE round_id = :round', ['round' => self::ROUND]);
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10800));

        $this->profile(self::OLIVIA);

        self::assertSame([], $this->timesOf(self::OLIVIA_PLAYER), 'nothing shows before the reveal');
        $hidden = $this->connection->fetchAllAssociative('SELECT id, release_at FROM hidden_result WHERE player_id = :player', ['player' => self::OLIVIA_PLAYER]);
        self::assertCount(1, $hidden);
        $link = $this->link();
        self::assertSame(OnlineProfileResultStatus::Hidden, $link?->status);
        self::assertSame($link->timeId->toString(), $hidden[0]['id']);
        self::assertSame($revealsAt->format('Y-m-d H:i'), substr(self::text($hidden[0]['release_at']), 0, 16));

        // The record lost after the save (a crash): the waiting row with our id is adopted, never refused
        $this->connection->executeStatement('DELETE FROM online_profile_result');
        $this->profile(self::OLIVIA);
        self::assertSame([OnlineProfileResultStatus::Hidden, $link->timeId->toString()], [$this->link()?->status, $this->link()?->timeId->toString()]);

        // The reveal: the release shows it - a row new to us, ours while it holds what was saved hidden, so it follows a
        // correction
        $this->connection->executeStatement('UPDATE puzzle SET hide_until = NULL WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_3000]);
        $this->connection->executeStatement('UPDATE competition_round_puzzle SET hides_everywhere = false WHERE round_id = :round', ['round' => self::ROUND]);
        $this->bus()->dispatch(new ReleaseHiddenResult($link->timeId->toString(), evenIfNotDue: true));
        $this->entityManager()->clear();
        self::assertSame([$link->timeId->toString()], array_column($this->timesOf(self::OLIVIA_PLAYER), 'id'));
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10805));
        $this->profile(self::OLIVIA);
        $corrected = $this->timesOf(self::OLIVIA_PLAYER);
        self::assertCount(1, $corrected);
        self::assertSame(10805, $corrected[0]['seconds_to_solve']);
    }

    public function testFirstTryOnlyWhenAnsweredAndACorrectionReplacesAnUntouchedResult(): void
    {
        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10800));
        $this->profile(self::OLIVIA);
        $first = $this->timesOf(self::OLIVIA_PLAYER);
        self::assertCount(1, $first);
        self::assertFalse($first[0]['first_attempt']);

        // "Was this your first try?" - Yes
        $this->bus()->dispatch(new AnswerOnlineResultWindow(self::COMPETITION, self::ROUND, self::OLIVIA, firstTry: true, keepPhoto: null, photoPublic: null));
        $this->entityManager()->clear();
        $this->handle($this->queuedProfileMessages()[0]);
        $answered = $this->timesOf(self::OLIVIA_PLAYER);
        self::assertSame($first[0]['id'], $answered[0]['id'], 'the same result, edited');
        self::assertTrue($answered[0]['first_attempt']);

        // The host corrects the official time: the untouched result follows (replaced, the old id buried)
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10805));
        $this->profile(self::OLIVIA);
        $corrected = $this->timesOf(self::OLIVIA_PLAYER);
        self::assertCount(1, $corrected);
        self::assertSame(10805, $corrected[0]['seconds_to_solve']);
        self::assertNotSame($first[0]['id'], $corrected[0]['id']);
        self::assertTrue($corrected[0]['first_attempt'], 'the answer stays');
        self::assertSame(1, self::number($this->connection->fetchOne('SELECT COUNT(*) FROM solving_time_graveyard WHERE solving_time_id = :id', ['id' => $first[0]['id']])));

        // The player changes the time by hand: theirs - a later correction leaves it alone
        $this->connection->executeStatement('UPDATE puzzle_solving_time SET seconds_to_solve = 10799 WHERE id = :id', ['id' => $corrected[0]['id']]);
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10810));
        $this->profile(self::OLIVIA);
        $touched = $this->timesOf(self::OLIVIA_PLAYER);
        self::assertSame([$corrected[0]['id'], 10799], [$touched[0]['id'], $touched[0]['seconds_to_solve']]);

        // The official result taken back: an untouched result goes, a touched one stays
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::none());
        $this->profile(self::OLIVIA);
        self::assertCount(1, $this->timesOf(self::OLIVIA_PLAYER));
    }

    public function testTakenBackTheResultGoesAndASecondFinishComesBack(): void
    {
        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(12000));
        $this->profile(self::OLIVIA);
        self::assertCount(1, $this->timesOf(self::OLIVIA_PLAYER));

        // "Keep puzzling" withdrew the automatic result
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::none());
        $this->profile(self::OLIVIA);
        self::assertSame([], $this->timesOf(self::OLIVIA_PLAYER));
        self::assertSame(OnlineProfileResultStatus::Removed, $this->link()?->status);

        // The real finish later: added again under another id
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(12000));
        $this->profile(self::OLIVIA);
        $again = $this->timesOf(self::OLIVIA_PLAYER);
        self::assertCount(1, $again);
        self::assertSame(12000, $again[0]['seconds_to_solve']);
    }

    public function testAResultAddedByHandBeforeWins(): void
    {
        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(12000));
        $this->connection->executeStatement(
            "INSERT INTO puzzle_solving_time (id, seconds_to_solve, player_id, puzzle_id, tracked_at, verified, first_attempt, unboxed, competition_round_id, suspicious, time_limit_typed)
             VALUES (:id, 12001, :player, :puzzle, " . TestClock::SQL_NOW . ", false, false, false, :round, false, false)",
            ['id' => Uuid::uuid7()->toString(), 'player' => self::OLIVIA_PLAYER, 'puzzle' => PuzzleFixture::PUZZLE_3000, 'round' => self::ROUND],
        );

        $this->profile(self::OLIVIA);

        self::assertCount(1, $this->timesOf(self::OLIVIA_PLAYER));
        self::assertSame([OnlineProfileResultStatus::Refused, 'already_there'], [$this->link()?->status, $this->link()?->reason]);
    }

    public function testATeamsMembersAreFilledInByCodeWhenSeenElseByName(): void
    {
        $team = $this->seedTeam(RoundCategory::Team, ['Olivia Team', 'Mike Team', 'Gina Guest']);
        $this->connection->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => $team['competitionId']]);
        [$olivia, $mike, $gina] = $team['members'];
        $this->linkMember($olivia['participantId'], PlayerFixture::PLAYER_REGULAR);
        $this->linkMember($mike['participantId'], PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->switchOn($olivia['participantId']);
        $this->switchOn($gina['participantId']);

        $teamEntity = $this->entityManager()->find(CompetitionTeam::class, $team['teamId']);
        assert($teamEntity instanceof CompetitionTeam);
        $teamEntity->recordResult(RoundEntryResult::finished(1500), null, TestClock::now());
        $this->entityManager()->flush();
        $this->entityManager()->clear();

        // Any member's message stands for the team - the guest's too
        $this->handle(new AddOnlineResultToProfile($team['roundId'], $gina['participantId']));

        $times = array_values(array_filter(
            $this->timesOf(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01),
            static fn (array $time): bool => $time['competition_round_id'] === $team['roundId'],
        ));
        self::assertCount(1, $times);
        self::assertIsString($times[0]['team']);
        $group = json_decode($times[0]['team'], true);
        self::assertIsArray($group);
        $puzzlers = $group['puzzlers'] ?? [];
        self::assertIsArray($puzzlers);
        $ids = array_map(static fn (mixed $p): mixed => is_array($p) ? $p['player_id'] ?? null : null, $puzzlers);
        $names = array_map(static fn (mixed $p): mixed => is_array($p) ? $p['player_name'] ?? null : null, $puzzlers);
        self::assertContains(strtolower(PlayerFixture::PLAYER_WITH_FAVORITES), $ids, 'Mike by his code');
        self::assertContains('Gina Guest', $names, 'a guest by the name on the list');

        // The partner's own message: nothing twice
        $this->handle(new AddOnlineResultToProfile($team['roundId'], $mike['participantId']));
        self::assertSame(1, self::number($this->connection->fetchOne('SELECT COUNT(*) FROM puzzle_solving_time WHERE competition_round_id = :round', ['round' => $team['roundId']])));
    }

    /**
     * A pair's result is on one profile: the other one is told that it went there and nothing of what became of it, and
     * changes nothing of it - nor, before it is there, whether the other one's photo is shown
     */
    public function testAPartnerIsToldNothingOfTheOtherOnesResultAndChangesNothingOfIt(): void
    {
        [$team, $entryId] = $this->pairWithAFinishPhoto();
        [$olivia, $mike] = $team['members'];

        $window = fn (array $member): array => $this->windowOf($member['token']);
        $answers = fn (): array => (array) $this->connection->fetchAssociative('SELECT result_first_try, result_photo_choice, result_photo_public FROM online_entry WHERE id = :id', ['id' => $entryId]);
        $answer = function (array $member, bool $yes) use ($team): void {
            $this->transport()->reset();
            $this->bus()->dispatch(new AnswerOnlineResultWindow($team['competitionId'], $team['roundId'], $member['participantId'], firstTry: $yes, keepPhoto: $yes, photoPublic: $yes));
            $this->entityManager()->clear();
        };

        // Nothing there yet: the first try is the pair's, the photo goes to Olivia's profile
        self::assertSame([null, null], [$window($mike)['result'], $window($mike)['photo']]);
        self::assertNotNull($window($olivia)['photo']);
        $answer($mike, true);
        self::assertSame(['result_first_try' => true, 'result_photo_choice' => null, 'result_photo_public' => null], $answers());

        $this->handle(new AddOnlineResultToProfile($team['roundId'], $mike['participantId']));
        self::assertSame('added', $window($olivia)['result']['status'] ?? null);
        $neutral = ['offered' => true, 'on' => true, 'result' => ['status' => 'teammates', 'url' => null, 'showsAtMs' => null, 'reason' => null], 'firstTry' => null, 'photo' => null];

        foreach ([['refused', 'too_fast'], ['refused', 'hidden_waiting'], ['hidden', null], ['added', 'first_try_taken'], ['added', null]] as [$status, $reason]) {
            $this->connection->executeStatement(
                'UPDATE online_profile_result SET status = :status, reason = :reason, reveals_at = :reveals WHERE round_id = :round',
                ['status' => $status, 'reason' => $reason, 'reveals' => $status === 'hidden' ? '2030-01-01 10:00:00' : null, 'round' => $team['roundId']],
            );
            self::assertSame($neutral, $window($mike), $status . ' ' . $reason);
        }

        // His page from before: nothing is stored, nothing is sent after the result
        $before = $answers();
        $answer($mike, false);
        self::assertSame([$before, []], [$answers(), $this->queuedProfileMessages()]);

        $answer($olivia, false);
        self::assertSame(['result_first_try' => false, 'result_photo_choice' => 'none', 'result_photo_public' => false], $answers());
        self::assertCount(1, $this->queuedProfileMessages());

        // Taken off: the next one may be his
        $this->connection->executeStatement("UPDATE online_profile_result SET status = 'removed' WHERE round_id = :round", ['round' => $team['roundId']]);
        self::assertSame('removed', $this->windowOf($mike['token'])['result']['status'] ?? null);
    }

    /**
     * What one of a pair decided about the photo is never applied on the other one's profile: the next one's own default
     * holds - before the result was anywhere, and after it was taken off again
     */
    #[DataProvider('provideAnswersOfTheOneBefore')]
    public function testThePhotoOnTheNextOnesProfileIsNotDecidedByTheOneBefore(null|bool $keep, null|bool $public, bool $wasOnTheirProfile): void
    {
        [$team, $entryId] = $this->pairWithAFinishPhoto();
        [$olivia, $mike] = $team['members'];
        $result = new AddOnlineResultToProfile($team['roundId'], $mike['participantId']);
        // Their first one, else the add refuses "first try"
        $this->connection->executeStatement('UPDATE puzzle_solving_time SET first_attempt = false WHERE puzzle_id = :puzzle', ['puzzle' => PuzzleFixture::PUZZLE_500_01]);

        $this->bus()->dispatch(new AnswerOnlineResultWindow($team['competitionId'], $team['roundId'], $olivia['participantId'], firstTry: true, keepPhoto: $keep, photoPublic: $public));
        $this->entityManager()->clear();

        if ($wasOnTheirProfile) {
            $this->handle($result);
            self::assertSame($keep === false ? null : $public, $this->photoShownOn(PlayerFixture::PLAYER_REGULAR, $team['roundId']), 'her own choice holds on her profile');
        }

        $this->bus()->dispatch(new ChangeOnlineResultToProfile($team['competitionId'], $olivia['participantId'], false));
        $this->entityManager()->clear();

        if ($wasOnTheirProfile) {
            $this->handle($result);
            self::assertNull($this->photoShownOn(PlayerFixture::PLAYER_REGULAR, $team['roundId']), 'taken off');
        }

        // His window offers the photo with his own default
        $photo = $this->windowOf($mike['token'])['photo'];
        self::assertSame([true, false], [$photo['kept'] ?? null, $photo['public'] ?? null]);

        $this->handle($result);
        self::assertFalse($this->photoShownOn(PlayerFixture::PLAYER_WITH_FAVORITES, $team['roundId']), 'the photo is there, as his own default has it: not shown to others');
        self::assertTrue($this->connection->fetchOne('SELECT first_attempt FROM puzzle_solving_time WHERE competition_round_id = :round', ['round' => $team['roundId']]), 'the first try is the pair\'s');

        // A later message changes nothing of it, his own answer does - and leaves nothing of hers behind
        $this->handle($result);
        self::assertFalse($this->photoShownOn(PlayerFixture::PLAYER_WITH_FAVORITES, $team['roundId']));
        $this->transport()->reset();
        $this->bus()->dispatch(new AnswerOnlineResultWindow($team['competitionId'], $team['roundId'], $mike['participantId'], firstTry: null, keepPhoto: $public === null ? null : true, photoPublic: $public === null ? true : null));
        $this->entityManager()->clear();
        $this->handle($this->queuedProfileMessages()[0]);
        self::assertSame($public === null, $this->photoShownOn(PlayerFixture::PLAYER_WITH_FAVORITES, $team['roundId']));
        self::assertSame(
            ['choice' => $public === null ? null : 'auto', 'public' => $public === null ? true : null, 'by' => $mike['participantId']],
            $this->connection->fetchAssociative('SELECT result_photo_choice AS choice, result_photo_public AS public, result_photo_decided_by_id AS by FROM online_entry WHERE id = :id', ['id' => $entryId]),
        );
    }

    /**
     * @return iterable<string, array{null|bool, null|bool, bool}>
     */
    public static function provideAnswersOfTheOneBefore(): iterable
    {
        yield 'shown to others, not added yet' => [null, true, false];
        yield 'removed, not added yet' => [false, null, false];
        yield 'shown to others, taken off again' => [null, true, true];
        yield 'removed, taken off again' => [false, null, true];
    }

    public function testAReplacedResultThatMovesToAnotherProfileLeavesShownToOthersBehind(): void
    {
        [$team] = $this->pairWithAFinishPhoto();
        [$olivia, $mike] = $team['members'];
        $result = new AddOnlineResultToProfile($team['roundId'], $mike['participantId']);
        $this->connection->executeStatement('UPDATE competition_participant SET online_result_to_profile = false WHERE id = :id', ['id' => $olivia['participantId']]);
        $this->entityManager()->clear();
        $this->bus()->dispatch(new AnswerOnlineResultWindow($team['competitionId'], $team['roundId'], $mike['participantId'], firstTry: null, keepPhoto: null, photoPublic: true));
        $this->entityManager()->clear();
        $this->handle($result);
        self::assertTrue($this->photoShownOn(PlayerFixture::PLAYER_WITH_FAVORITES, $team['roundId']));

        // Her switch on again, then the time corrected: hers now, and nobody asked her about the photo
        $this->switchOn($olivia['participantId']);
        $this->connection->executeStatement('UPDATE competition_team SET result_seconds = 1505 WHERE id = :id', ['id' => $team['teamId']]);
        $this->handle($result);
        self::assertNull($this->photoShownOn(PlayerFixture::PLAYER_WITH_FAVORITES, $team['roundId']));
        self::assertFalse($this->photoShownOn(PlayerFixture::PLAYER_REGULAR, $team['roundId']));
    }

    /**
     * Answers stored before the one who gave them was: a solo entry's are its person's, a pair's are nobody's
     */
    public function testAnAnswerOfNobodyKnownCountsForASoloEntryOnly(): void
    {
        [$team, $entryId] = $this->pairWithAFinishPhoto();
        $this->connection->executeStatement("UPDATE online_entry SET result_photo_choice = 'none', result_photo_public = true WHERE id = :id", ['id' => $entryId]);
        $photo = $this->windowOf($team['members'][0]['token'])['photo'];
        self::assertSame([true, false], [$photo['kept'] ?? null, $photo['public'] ?? null]);

        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        $this->seedFinishBurst();
        $answered = function (string $choice): null|bool {
            $this->connection->executeStatement(
                'UPDATE online_entry SET result_photo_choice = :choice, result_photo_public = true WHERE id = :id',
                ['choice' => $choice, 'id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED],
            );
            $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished($choice === 'auto' ? 10800 : 10805));
            $this->profile(self::OLIVIA);
            $time = $this->timesOf(self::OLIVIA_PLAYER)[0];

            return $time['finished_puzzle_photo'] === null ? null : $this->shownToEveryone($time['id']);
        };
        self::assertTrue($answered('auto'));
        self::assertNull($answered('none'));
    }

    public function testTheSharpestStillAfterDoneBecomesThePhotoAndRemoveTakesItOff(): void
    {
        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        [$burstId, $sharpOffset, $sharp] = $this->seedFinishBurst();

        $photos = self::getContainer()->get(OnlineResultPhotos::class);
        $participant = $this->entityManager()->find(CompetitionParticipant::class, self::OLIVIA);
        assert($participant instanceof CompetitionParticipant);
        $still = $photos->stillOf($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $participant);
        self::assertNotNull($still);
        self::assertSame([$burstId, $sharpOffset, strlen($sharp)], [$still->media->id->toString(), $still->offset, $still->length]);
        $file = $photos->fileOf($still);
        self::assertSame($sharp, file_get_contents((string) $file?->getPathname()), 'exactly the frame\'s bytes');
        $photos->forget();

        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10800));
        $this->profile(self::OLIVIA);
        $time = $this->timesOf(self::OLIVIA_PLAYER)[0];
        self::assertNotNull($time['finished_puzzle_photo'], 'the photo went with the result');
        self::assertSame($time['finished_puzzle_photo'], $this->link()?->photoPath);

        // "Remove" in the window: the cover goes, the result stays
        $this->bus()->dispatch(new AnswerOnlineResultWindow(self::COMPETITION, self::ROUND, self::OLIVIA, firstTry: null, keepPhoto: false, photoPublic: null));
        $this->entityManager()->clear();
        $this->handle($this->queuedProfileMessages()[0]);
        $after = $this->timesOf(self::OLIVIA_PLAYER);
        self::assertSame([$time['id'], null], [$after[0]['id'], $after[0]['finished_puzzle_photo']]);

        // Consent to the photos withdrawn: no still at all
        $this->connection->executeStatement('UPDATE online_entry SET result_photo_choice = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $participant->withdrawOnlineMediaConsent(TestClock::now());
        self::assertNull($photos->stillOf($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $participant));
    }

    public function testAPrivatePhotoIsNeverShownAndAHideOnTheResultPageStays(): void
    {
        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        $this->seedFinishBurst();
        // "Show to others": no - answered before the result exists
        $this->bus()->dispatch(new AnswerOnlineResultWindow(self::COMPETITION, self::ROUND, self::OLIVIA, firstTry: null, keepPhoto: null, photoPublic: false));
        $this->entityManager()->clear();
        $this->transport()->reset();
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10800));

        // Every write on the way is watched: the photo is never shown to others, not for a moment
        $watch = new class ($this->connection) {
            /** @var list<bool> */
            public array $seen = [];

            public function __construct(private readonly Connection $connection)
            {
            }

            public function postFlush(PostFlushEventArgs $args): void
            {
                $shown = $this->connection->fetchFirstColumn(
                    'SELECT ' . ResultPhotosVisibility::sqlShownToEveryone('pst', 'p') . ' FROM puzzle_solving_time pst INNER JOIN puzzle p ON p.id = pst.puzzle_id'
                    . ' WHERE pst.player_id = :player AND pst.puzzle_id = :puzzle AND pst.finished_puzzle_photo IS NOT NULL',
                    ['player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => PuzzleFixture::PUZZLE_3000, 'now' => TestClock::now()->format('Y-m-d H:i:s')],
                );

                foreach ($shown as $value) {
                    $this->seen[] = (bool) $value;
                }
            }
        };
        $events = $this->entityManager()->getEventManager();
        $events->addEventListener([Events::postFlush], $watch);

        try {
            $this->profile(self::OLIVIA);
        } finally {
            $events->removeEventListener([Events::postFlush], $watch);
        }

        $time = $this->timesOf(self::OLIVIA_PLAYER)[0];
        self::assertNotNull($time['finished_puzzle_photo']);
        self::assertNotSame([], $watch->seen, 'the result with its photo was watched');
        self::assertNotContains(true, $watch->seen, 'never shown to others on the way');
        self::assertFalse($this->shownToEveryone($time['id']));

        // Yes in the window: shown
        $this->bus()->dispatch(new AnswerOnlineResultWindow(self::COMPETITION, self::ROUND, self::OLIVIA, firstTry: null, keepPhoto: null, photoPublic: true));
        $this->entityManager()->clear();
        $this->handle($this->queuedProfileMessages()[0]);
        self::assertTrue($this->shownToEveryone($time['id']));

        // Hidden again on the result page - a later answer about something else leaves it hidden
        $this->bus()->dispatch(new SetResultPhotosPublic($time['id'], self::OLIVIA_PLAYER, false));
        $this->entityManager()->clear();
        $this->bus()->dispatch(new AnswerOnlineResultWindow(self::COMPETITION, self::ROUND, self::OLIVIA, firstTry: true, keepPhoto: null, photoPublic: null));
        $this->entityManager()->clear();
        $this->handle($this->queuedProfileMessages()[0]);
        self::assertTrue($this->timesOf(self::OLIVIA_PLAYER)[0]['first_attempt'], 'the answer went through');
        self::assertFalse($this->shownToEveryone($time['id']), 'the result page\'s choice stays');

        // ... and through a correction, which replaces the result
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10805));
        $this->profile(self::OLIVIA);
        $replaced = $this->timesOf(self::OLIVIA_PLAYER);
        self::assertCount(1, $replaced);
        self::assertNotSame($time['id'], $replaced[0]['id'], 'replaced');
        self::assertNotNull($replaced[0]['finished_puzzle_photo']);
        self::assertFalse($this->shownToEveryone($replaced[0]['id']), 'the replacement keeps the hide');
    }

    /**
     * A pair with its finish confirmed and the photo of it, Olivia the captain
     *
     * @return array{array{competitionId: string, roundId: string, teamId: string, members: list<array{participantId: string, rowId: string, token: string, name: string}>}, string} the pair, its online entry
     */
    private function pairWithAFinishPhoto(): array
    {
        $team = $this->seedTeam(RoundCategory::Duo, ['Olivia Duo', 'Mike Duo']);
        [$olivia, $mike] = $team['members'];
        $this->linkMember($olivia['participantId'], PlayerFixture::PLAYER_REGULAR);
        $this->linkMember($mike['participantId'], PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->connection->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => $team['competitionId']]);
        $this->connection->executeStatement('UPDATE competition_team SET online_captain_round_id = :captain, result_seconds = 1500 WHERE id = :id', ['captain' => $olivia['rowId'], 'id' => $team['teamId']]);
        $this->entityManager()->clear();
        $momentMs = TestClock::now()->getTimestamp() * 1000 - 600_000;
        $entryId = $this->onlineEntryOf($olivia['rowId'])->id->toString();
        $this->connection->executeStatement('UPDATE online_entry SET confirmed_moment_ms = :moment WHERE id = :id', ['moment' => $momentMs, 'id' => $entryId]);
        $this->entityManager()->clear();
        $photo = $this->evidence($this->onlineEntryOf($olivia['rowId']), OnlineMediaKind::Button, $momentMs, verified: true);
        self::getContainer()->get(FakeOnlineMediaStorage::class)->putContent($photo->store, $photo->objectKey, self::jpeg(sharp: true, seed: 1));

        return [$team, $entryId];
    }

    /**
     * The photo of the round's result on this player's profile: is it shown to others? null = no result there, or no photo
     *
     * @phpstan-impure
     */
    private function photoShownOn(string $playerId, string $roundId): null|bool
    {
        foreach ($this->timesOf($playerId, PuzzleFixture::PUZZLE_500_01) as $time) {
            if ($time['competition_round_id'] === $roundId && $time['finished_puzzle_photo'] !== null) {
                return $this->shownToEveryone($time['id']);
            }
        }

        return null;
    }

    /**
     * @phpstan-impure
     *
     * @return array{offered: bool, on: null|bool, result: null|array{status: string, url: null|string, showsAtMs: null|int, reason: null|string}, firstTry: null|bool, photo: null|array{url: string, offset: null|int, length: null|int, kept: bool, public: bool}}
     */
    private function windowOf(string $token): array
    {
        $this->entityManager()->clear();

        return self::getContainer()->get(OnlineProfileWindow::class)->of(self::getContainer()->get(OnlineAccess::class)->forToken($token));
    }

    /**
     * The burst around Done: hands still on the puzzle at +0.5 s (sharpest, too early), a blurred frame at +1.5 s, a sharp
     * one at +2.5 s - the one with the most bytes among those 1-4 s after Done; a button photo too (a frame of the burst
     * wins)
     *
     * @return array{string, int, string} the burst's id, the sharp frame's offset, its bytes
     */
    private function seedFinishBurst(): array
    {
        $momentMs = TestClock::now()->getTimestamp() * 1000 - 600_000;
        $this->connection->executeStatement('UPDATE online_entry SET confirmed_moment_ms = :moment WHERE id = :id', ['moment' => $momentMs, 'id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED]);
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);

        $early = self::jpeg(sharp: true, seed: 1);
        $blurred = self::jpeg(sharp: false, seed: 2);
        $sharp = self::jpeg(sharp: true, seed: 3);
        self::assertGreaterThan(strlen($blurred), strlen($sharp));
        $manifest = [
            ['offset' => 0, 'length' => strlen($early), 'captureMs' => $momentMs + 500],
            ['offset' => strlen($early), 'length' => strlen($blurred), 'captureMs' => $momentMs + 1_500],
            ['offset' => strlen($early) + strlen($blurred), 'length' => strlen($sharp), 'captureMs' => $momentMs + 2_500.4],
        ];
        $burst = $this->evidence($onlineEntry, OnlineMediaKind::Burst, $momentMs - 5_000, manifest: $manifest, verified: true);
        self::getContainer()->get(FakeOnlineMediaStorage::class)->putContent($burst->store, $burst->objectKey, $early . $blurred . $sharp);
        $this->evidence($onlineEntry, OnlineMediaKind::Button, $momentMs, verified: true);
        $this->entityManager()->clear();

        return [$burst->id->toString(), strlen($early) + strlen($blurred), $sharp];
    }

    private function shownToEveryone(string $timeId): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT ' . ResultPhotosVisibility::sqlShownToEveryone('pst', 'p') . ' FROM puzzle_solving_time pst INNER JOIN puzzle p ON p.id = pst.puzzle_id WHERE pst.id = :id',
            ['id' => $timeId, 'now' => TestClock::now()->format('Y-m-d H:i:s')],
        );
    }

    private static function jpeg(bool $sharp, int $seed): string
    {
        mt_srand($seed);
        $image = imagecreatetruecolor(320, 240);
        assert($image !== false);

        for ($x = 0; $x < 320; $x += $sharp ? 2 : 40) {
            for ($y = 0; $y < 240; $y += $sharp ? 2 : 40) {
                $color = imagecolorallocate($image, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
                assert($color !== false);
                imagefilledrectangle($image, $x, $y, $x + ($sharp ? 1 : 39), $y + ($sharp ? 1 : 39), $color);
            }
        }

        ob_start();
        imagejpeg($image, null, 85);

        return (string) ob_get_clean();
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private static function number(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private function linkMember(string $participantId, string $playerId): void
    {
        $participant = $this->entityManager()->find(CompetitionParticipant::class, $participantId);
        $player = $this->entityManager()->find(Player::class, $playerId);
        assert($participant instanceof CompetitionParticipant && $player instanceof Player);
        $participant->connect($player, TestClock::now()->modify('-1 hour'));
        $participant->confirmOnlineLink(TestClock::now()->modify('-1 hour'));
        $this->entityManager()->flush();
        $this->entityManager()->clear();
    }

    private function publishEvent(): void
    {
        $this->connection->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::COMPETITION]);
    }

    private function switchOn(string $participantId): void
    {
        $this->connection->executeStatement('UPDATE competition_participant SET online_result_to_profile = true WHERE id = :id', ['id' => $participantId]);
    }

    private function officialResult(string $entryId, RoundEntryResult $result): void
    {
        $entry = $this->entityManager()->find(CompetitionParticipantRound::class, $entryId);
        assert($entry instanceof CompetitionParticipantRound);
        $entry->recordResult($result, null, TestClock::now());
        $this->entityManager()->flush();
        $this->entityManager()->clear();
    }

    /**
     * A running round, Olivia tapped Done after OWN_SECONDS - four hours for 3000 pieces, a plausible time (SuspiciousPpm)
     */
    private function automaticRound(OnlineConfirmation $confirmation): void
    {
        $this->connection->executeStatement('UPDATE competition_round SET minutes_limit = 240 WHERE id = :id', ['id' => self::ROUND]);
        $this->ownMomentMs = $this->startOnlineRound(4 * 3600) + self::OWN_SECONDS * 1000;
        $this->changeConfirmation($confirmation);
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $this->ownMomentMs, $this->ownMomentMs + 300);
        $this->entityManager()->clear();
    }

    private function changeConfirmation(OnlineConfirmation $confirmation): void
    {
        $onlineRound = self::getContainer()->get(OnlineRoundRepository::class)->ofRound(self::ROUND);
        assert($onlineRound !== null);
        $onlineRound->changeTimingMode(OnlineCameraMode::None, $confirmation);
        $this->entityManager()->flush();
        $this->entityManager()->clear();
    }

    private function ownTimeOnTheProfile(): void
    {
        $this->publishEvent();
        $this->switchOn(self::OLIVIA);
        $this->automaticRound(OnlineConfirmation::Automatic);
        $this->handle(new AutoConfirmOnlineFinish(self::COMPETITION, self::ROUND, self::OLIVIA));
        $this->handleQueued();
        self::assertSame([self::OWN_SECONDS], array_column($this->timesOf(self::OLIVIA_PLAYER), 'seconds_to_solve'));
    }

    private function publishResults(): void
    {
        $this->transport()->reset();
        $this->bus()->dispatch(new PublishRoundResults(self::COMPETITION, self::ROUND));
        $this->entityManager()->clear();

        foreach ($this->transport()->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof OfficialRoundResultsPublished) {
                $this->transport()->reset();
                $this->handle($envelope->getMessage());
                $this->handleQueued();

                return;
            }
        }

        self::fail('publishing is news');
    }

    private function handleQueued(): void
    {
        foreach ($this->queuedProfileMessages() as $message) {
            $this->handle($message);
        }
    }

    /**
     * @return list<array{string, null|int}>
     */
    private function idsAndSeconds(): array
    {
        return array_map(static fn (array $time): array => [$time['id'], $time['seconds_to_solve']], $this->timesOf(self::OLIVIA_PLAYER));
    }

    private function atTheDesk(RoundEntryResult $from, RoundEntryResult $to): void
    {
        $this->bus()->dispatch(new RecordRoundResults(
            competitionId: self::COMPETITION,
            roundId: self::ROUND,
            actingPlayerId: PlayerFixture::PLAYER_WITH_STRIPE,
            changes: [RoundResultChange::forEntry(
                clientChangeId: Uuid::uuid7()->toString(),
                entry: RoundEntryRef::participantRound(OnlineRoundsFixture::ENTRY_CONNECTED),
                field: RoundResultField::Result,
                from: $from,
                to: $to,
            )],
        ));
        $this->entityManager()->clear();
    }

    private function profile(string $participantId): void
    {
        $this->handle(new AddOnlineResultToProfile(self::ROUND, $participantId));
    }

    private function link(): null|\SpeedPuzzling\Web\Entity\OnlineProfileResult
    {
        $this->entityManager()->clear();

        return self::getContainer()->get(OnlineProfileResultRepository::class)->ofEntry(self::ROUND, 'participant_round:' . strtolower(OnlineRoundsFixture::ENTRY_CONNECTED));
    }

    /**
     * @return list<array{id: string, seconds_to_solve: null|int, created_via: null|string, competition_round_id: null|string, first_attempt: bool, team: null|string, finished_puzzle_photo: null|string, comment: null|string}>
     */
    private function timesOf(string $playerId, string $puzzleId = PuzzleFixture::PUZZLE_3000): array
    {
        /** @var list<array{id: string, seconds_to_solve: null|int, created_via: null|string, competition_round_id: null|string, first_attempt: bool, team: null|string, finished_puzzle_photo: null|string, comment: null|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, seconds_to_solve, created_via, competition_round_id, first_attempt, team, finished_puzzle_photo, comment FROM puzzle_solving_time WHERE player_id = :player AND puzzle_id = :puzzle ORDER BY tracked_at',
            ['player' => $playerId, 'puzzle' => $puzzleId],
        );

        return $rows;
    }

    private function handle(object $message): void
    {
        $this->bus()->dispatch($message, [new ReceivedStamp('async')]);
        $this->entityManager()->clear();
    }

    private function bus(): MessageBusInterface
    {
        return self::getContainer()->get(MessageBusInterface::class);
    }

    /**
     * @return list<AddOnlineResultToProfile>
     */
    private function queuedProfileMessages(): array
    {
        $messages = array_values(array_filter(array_map(
            static fn (Envelope $envelope): object => $envelope->getMessage(),
            $this->transport()->getSent(),
        ), static fn (object $message): bool => $message instanceof AddOnlineResultToProfile));
        $this->transport()->reset();

        /** @var list<AddOnlineResultToProfile> $messages */
        return $messages;
    }

    private function transport(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        assert($transport instanceof InMemoryTransport);

        return $transport;
    }
}
