<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Exceptions\CompetitionParticipantNotFound;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineCallsWhilePuzzlingLocked;
use SpeedPuzzling\Web\Exceptions\OnlineCallsWhilePuzzlingNotOffered;
use SpeedPuzzling\Web\Exceptions\OnlineDetectionModeLocked;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineRoundNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineTimingNotAvailable;
use SpeedPuzzling\Web\Exceptions\OnlineTimingNotUsed;
use SpeedPuzzling\Web\Exceptions\ParticipantIsWaitlisted;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\GenerateOnlineTokens;
use SpeedPuzzling\Web\Message\RegenerateOnlineToken;
use SpeedPuzzling\Web\Message\ResetRoundStopwatch;
use SpeedPuzzling\Web\Message\UpdateOnlineRoundSettings;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\OnlineCallsWhilePuzzling;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineMissingPieceRule;
use SpeedPuzzling\Web\Value\OnlineTimingAvailability;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The organiser's set-up of online timing (docs/features/online-competitions/, contract §4, stream C1):
 * EnableOnlineRound, UpdateOnlineRoundSettings, GenerateOnlineTokens, RegenerateOnlineToken - on the Online Test Cup
 * (OnlineRoundsFixture: Olivia and Arthur have links, Nora has none), with a second solo round and people added here.
 * Every assertion reads the rows back with SQL.
 */
final class OnlineRoundSetUpHandlersTest extends KernelTestCase
{
    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string SECOND_ROUND = '018d0050-0000-0000-0000-0000000001a1';
    private const string PAIRS_ROUND = '018d0050-0000-0000-0000-0000000001a2';
    private const string REMOVED = '018d0050-0000-0000-0000-0000000002a1';
    private const string WAITLISTED = '018d0050-0000-0000-0000-0000000002a2';

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testEnablingCreatesTheSettingsWithTheDefaultsAndGivesTheMissingLinks(): void
    {
        $this->addRound(self::SECOND_ROUND, 'Second Round', 'solo');
        $this->addPeopleWhoDoNotCompete();
        $before = $this->tokens();

        self::assertSame(1, $this->enable(self::SECOND_ROUND));

        $row = $this->database->fetchAssociative('SELECT * FROM online_round WHERE round_id = :round', ['round' => self::SECOND_ROUND]);
        self::assertIsArray($row);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $row['enabled_by_id']);
        self::assertSame(OnlineDetectionMode::Off->value, $row['detection_mode']);
        self::assertSame(OnlineUnfinishedMeasure::PiecesLeft->value, $row['unfinished_measure']);
        self::assertSame(OnlineMissingPieceRule::CompleteRequired->value, $row['missing_piece_rule']);
        self::assertFalse($row['video_enabled']);
        self::assertFalse($row['participants_see_each_other']);
        self::assertFalse($row['studio_enabled']);
        self::assertFalse($row['recording_enabled']);

        $after = $this->tokens();
        // Links already given stay; Nora (going, none yet) got hers; removed and waitlisted people get none
        self::assertSame(OnlineRoundsFixture::TOKEN_CONNECTED, $after[OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        self::assertSame(OnlineRoundsFixture::TOKEN_ANONYMOUS, $after[OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        self::assertNull($before[OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN]);
        self::assertIsString($after[OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN]);
        self::assertTrue(OnlineToken::looksValid($after[OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN]));
        self::assertNull($after[self::REMOVED]);
        self::assertNull($after[self::WAITLISTED]);
        self::assertNotNull($this->database->fetchOne(
            'SELECT online_token_created_at FROM competition_participant WHERE id = :id',
            ['id' => OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN],
        ));
    }

    public function testEnablingAgainChangesNothing(): void
    {
        $this->addRound(self::SECOND_ROUND, 'Second Round', 'solo');
        $this->enable(self::SECOND_ROUND);
        $tokens = $this->tokens();
        $settings = $this->database->fetchAssociative('SELECT * FROM online_round WHERE round_id = :round', ['round' => self::SECOND_ROUND]);

        self::assertSame(0, $this->enable(self::SECOND_ROUND));
        // The fixture's round, on already
        self::assertSame(0, $this->enable(OnlineRoundsFixture::ROUND_ONLINE_SOLO));

        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM online_round WHERE round_id = :round', ['round' => self::SECOND_ROUND]));
        self::assertSame($settings, $this->database->fetchAssociative('SELECT * FROM online_round WHERE round_id = :round', ['round' => self::SECOND_ROUND]));
        self::assertSame($tokens, $this->tokens());
        self::assertSame(OnlineRoundsFixture::ONLINE_ROUND_SOLO, $this->database->fetchOne('SELECT id FROM online_round WHERE round_id = :round', ['round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]));
    }

    public function testEnablingRefusesARoundThatCannotUseOnlineTiming(): void
    {
        // A pair round can use it since join-link.md §3.3 (stream B) - the team competes on one online entry
        $this->addRound(self::PAIRS_ROUND, 'Pairs Round', 'duo');
        $this->enable(self::PAIRS_ROUND);
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM online_round WHERE round_id = :pairs', ['pairs' => self::PAIRS_ROUND]));

        try {
            $this->enable(OfficialResultsFixture::ROUND_GROUP_A, OfficialResultsFixture::COMPETITION_RESULTS_CUP);
            self::fail('An in-person event has no online timing');
        } catch (OnlineTimingNotAvailable $refused) {
            self::assertSame(OnlineTimingAvailability::InPersonEvent, $refused->availability);
        }

        self::assertSame(0, $this->database->fetchOne(
            'SELECT COUNT(*) FROM online_round WHERE round_id = :groupA',
            ['groupA' => OfficialResultsFixture::ROUND_GROUP_A],
        ));
        self::assertSame(0, $this->database->fetchOne(
            'SELECT COUNT(*) FROM competition_participant WHERE competition_id = :competition AND online_token IS NOT NULL',
            ['competition' => OfficialResultsFixture::COMPETITION_RESULTS_CUP],
        ));
    }

    public function testEnablingRefusesARoundOfAnotherEvent(): void
    {
        $this->expectException(CompetitionRoundNotFound::class);

        // Authorised for the Results Cup, a round of the Online Test Cup
        $this->enable(OnlineRoundsFixture::ROUND_ONLINE_SOLO, OfficialResultsFixture::COMPETITION_RESULTS_CUP);
    }

    public function testTheSettingsChangeAllAtOnce(): void
    {
        $this->messageBus->dispatch(new UpdateOnlineRoundSettings(
            roundId: OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            detectionMode: OnlineDetectionMode::Shadow,
            videoEnabled: true,
            participantsSeeEachOther: true,
            studioEnabled: true,
            recordingEnabled: true,
            unfinishedMeasure: OnlineUnfinishedMeasure::PiecesPlaced,
            missingPieceRule: OnlineMissingPieceRule::PenaltyFiveSeconds,
        ));

        $row = $this->database->fetchAssociative('SELECT * FROM online_round WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);
        self::assertIsArray($row);
        self::assertSame('shadow', $row['detection_mode']);
        self::assertSame('placed', $row['unfinished_measure']);
        self::assertSame('penalty_5s', $row['missing_piece_rule']);
        self::assertTrue($row['video_enabled']);
        self::assertTrue($row['participants_see_each_other']);
        self::assertTrue($row['studio_enabled']);
        self::assertTrue($row['recording_enabled']);
        // Who turned it on and when stays
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $row['enabled_by_id']);
    }

    /**
     * Everybody is asked before the start whether others may see them while they puzzle: after it the handler refuses more,
     * also of who sends past the page's form - and nothing of the same message is stored
     */
    public function testTheCamerasWhilePuzzlingOnlyGoDownOnceTheRoundHasAStart(): void
    {
        $change = fn (OnlineCallsWhilePuzzling $calls, OnlineMissingPieceRule $rule) => $this->messageBus->dispatch(new UpdateOnlineRoundSettings(
            roundId: OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            detectionMode: OnlineDetectionMode::Off,
            videoEnabled: true,
            participantsSeeEachOther: true,
            studioEnabled: false,
            recordingEnabled: false,
            unfinishedMeasure: OnlineUnfinishedMeasure::PiecesLeft,
            missingPieceRule: $rule,
            callsWhilePuzzling: $calls,
        ));
        $stored = fn (): mixed => $this->database->fetchNumeric('SELECT calls_while_puzzling, calls_while_puzzling_since IS NOT NULL, missing_piece_rule FROM online_round WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);

        // On the filming phone too: not built, so refused although the form is not asked
        try {
            $change(OnlineCallsWhilePuzzling::Everywhere, OnlineMissingPieceRule::PenaltyFiveSeconds);
            self::fail('No page shows it');
        } catch (OnlineCallsWhilePuzzlingNotOffered) {
            self::assertSame(['nobody', false, 'complete_required'], $stored());
        }

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $change(OnlineCallsWhilePuzzling::SecondScreen, OnlineMissingPieceRule::CompleteRequired);
        self::assertSame(['second_screen', true, 'complete_required'], $stored());

        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $change(OnlineCallsWhilePuzzling::Nobody, OnlineMissingPieceRule::CompleteRequired);
        $this->database->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        try {
            $change(OnlineCallsWhilePuzzling::SecondScreen, OnlineMissingPieceRule::PenaltyFiveSeconds);
            self::fail('More than they were asked for');
        } catch (OnlineCallsWhilePuzzlingLocked) {
            self::assertSame(['nobody', false, 'complete_required'], $stored());
        }

        // Less at any time
        $this->database->executeStatement("UPDATE online_round SET calls_while_puzzling = 'second_screen', calls_while_puzzling_since = '2026-10-14 11:00:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $change(OnlineCallsWhilePuzzling::Nobody, OnlineMissingPieceRule::CompleteRequired);
        self::assertSame(['nobody', false, 'complete_required'], $stored());
    }

    public function testSettingsOfARoundWithoutOnlineTimingAreRefused(): void
    {
        $this->expectException(OnlineRoundNotFound::class);

        $this->messageBus->dispatch(new UpdateOnlineRoundSettings(
            roundId: OfficialResultsFixture::ROUND_GROUP_A,
            detectionMode: OnlineDetectionMode::On,
            videoEnabled: false,
            participantsSeeEachOther: false,
            studioEnabled: false,
            recordingEnabled: false,
            unfinishedMeasure: OnlineUnfinishedMeasure::PiecesLeft,
            missingPieceRule: OnlineMissingPieceRule::CompleteRequired,
        ));
    }

    public function testGeneratingGivesLinksOnlyToWhoeverGoesWithoutOne(): void
    {
        $this->addPeopleWhoDoNotCompete();
        $before = $this->tokens();

        self::assertSame(1, $this->generate(self::COMPETITION));

        $after = $this->tokens();
        self::assertSame($before[OnlineRoundsFixture::PARTICIPANT_CONNECTED], $after[OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        self::assertSame($before[OnlineRoundsFixture::PARTICIPANT_ANONYMOUS], $after[OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);
        self::assertIsString($after[OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN]);
        self::assertNull($after[self::REMOVED]);
        self::assertNull($after[self::WAITLISTED]);

        // Nothing left to give
        self::assertSame(0, $this->generate(self::COMPETITION));
        self::assertSame($after, $this->tokens());
    }

    public function testLinksAreRefusedForAnEventWithoutOnlineTiming(): void
    {
        try {
            $this->messageBus->dispatch(new GenerateOnlineTokens(OfficialResultsFixture::COMPETITION_RESULTS_CUP));
            self::fail('Links for an in-person event');
        } catch (OnlineTimingNotUsed) {
        }

        try {
            $this->messageBus->dispatch(new RegenerateOnlineToken(OfficialResultsFixture::COMPETITION_RESULTS_CUP, OfficialResultsFixture::PARTICIPANT_ANNA));
            self::fail('A new link at an in-person event');
        } catch (OnlineTimingNotUsed) {
        }

        // The Online Test Cup without its round's online timing - its links would open nothing
        $this->database->executeStatement('DELETE FROM online_round WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);

        try {
            $this->generate(self::COMPETITION);
            self::fail('No round uses online timing');
        } catch (OnlineTimingNotUsed) {
        }

        self::assertSame(0, $this->database->fetchOne(
            'SELECT COUNT(*) FROM competition_participant WHERE competition_id = :competition AND online_token IS NOT NULL',
            ['competition' => OfficialResultsFixture::COMPETITION_RESULTS_CUP],
        ));
        self::assertNull($this->tokens()[OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN]);
    }

    public function testANewLinkReplacesTheOldOneAndAnswersIt(): void
    {
        $replaced = $this->messageBus->dispatch(new RegenerateOnlineToken(self::COMPETITION, OnlineRoundsFixture::PARTICIPANT_CONNECTED))
            ->last(HandledStamp::class)?->getResult();

        // The caller forgets the old link's cached heartbeat lookup once this is committed (OnlineAccessLight::forget())
        self::assertSame(OnlineRoundsFixture::TOKEN_CONNECTED, $replaced);

        $token = $this->tokens()[OnlineRoundsFixture::PARTICIPANT_CONNECTED];
        self::assertIsString($token);
        self::assertTrue(OnlineToken::looksValid($token));
        self::assertNotSame(OnlineRoundsFixture::TOKEN_CONNECTED, $token);
        // The others keep theirs
        self::assertSame(OnlineRoundsFixture::TOKEN_ANONYMOUS, $this->tokens()[OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]);

        $repository = self::getContainer()->get(CompetitionParticipantRepository::class);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame(OnlineRoundsFixture::PARTICIPANT_CONNECTED, $repository->getByOnlineToken($token)->id->toString());

        $this->expectException(OnlineLinkNotFound::class);
        $repository->getByOnlineToken(OnlineRoundsFixture::TOKEN_CONNECTED);
    }

    /**
     * The row is read again under the lock: a token another request put there after this one read the participant is
     * the one replaced and answered - never the stale one of the identity map
     */
    public function testANewLinkReplacesTheTokenAsItIsNowNotAsItWasRead(): void
    {
        $repository = self::getContainer()->get(CompetitionParticipantRepository::class);
        $stale = $repository->get(OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertSame(OnlineRoundsFixture::TOKEN_CONNECTED, $stale->onlineToken);

        // Another "New link" committed meanwhile
        $this->database->executeStatement(
            "UPDATE competition_participant SET online_token = 'MeanwhileTestCupToken2' WHERE id = :id",
            ['id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED],
        );

        $replaced = $this->messageBus->dispatch(new RegenerateOnlineToken(self::COMPETITION, OnlineRoundsFixture::PARTICIPANT_CONNECTED))
            ->last(HandledStamp::class)?->getResult();

        self::assertSame('MeanwhileTestCupToken2', $replaced);
        self::assertNotContains($this->tokens()[OnlineRoundsFixture::PARTICIPANT_CONNECTED], [OnlineRoundsFixture::TOKEN_CONNECTED, 'MeanwhileTestCupToken2']);
    }

    public function testANewLinkForSomebodyWithoutOneIsTheirFirst(): void
    {
        $replaced = $this->messageBus->dispatch(new RegenerateOnlineToken(self::COMPETITION, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN))
            ->last(HandledStamp::class)?->getResult();

        self::assertNull($replaced);
        self::assertIsString($this->tokens()[OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN]);
    }

    public function testRemovedPeopleAndOtherEventsGetNoNewLink(): void
    {
        $this->addPeopleWhoDoNotCompete();

        foreach ([[self::COMPETITION, self::REMOVED], [OfficialResultsFixture::COMPETITION_RESULTS_CUP, OnlineRoundsFixture::PARTICIPANT_CONNECTED]] as [$competitionId, $participantId]) {
            try {
                $this->messageBus->dispatch(new RegenerateOnlineToken($competitionId, $participantId));
                self::fail('Not a participant of the event the organiser was authorised for: ' . $participantId);
            } catch (CompetitionParticipantNotFound) {
            }
        }

        try {
            $this->messageBus->dispatch(new RegenerateOnlineToken(self::COMPETITION, self::WAITLISTED));
            self::fail('A waitlisted participant holds no spot - no link');
        } catch (ParticipantIsWaitlisted) {
        }

        $tokens = $this->tokens();
        self::assertNull($tokens[self::REMOVED]);
        self::assertNull($tokens[self::WAITLISTED]);
        self::assertSame(OnlineRoundsFixture::TOKEN_CONNECTED, $tokens[OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
    }

    /**
     * Stream SP: finish detection is fixed from the round's start - a scheduled start, running, over - until a Reset;
     * another mode is refused before anything changes, the same mode with other settings is saved
     */
    public function testFinishDetectionIsFixedFromTheStartUntilAReset(): void
    {
        foreach (['scheduled' => ['scheduled', '+1 hour', null], 'running' => ['running', '-5 minutes', null], 'ended' => ['stopped', '-90 minutes', '-30 minutes']] as $case => [$status, $startedAt, $stoppedAt]) {
            $this->setStopwatch($status, $startedAt, $stoppedAt);

            try {
                $this->updateSettings(OnlineDetectionMode::On, videoEnabled: true);
                self::fail('Another finish detection while the round is ' . $case);
            } catch (OnlineDetectionModeLocked $refused) {
                self::assertSame(409, $refused->getStatusCode());
            }

            self::assertSame(['off', false], $this->detectionAndVideo(), $case . ': nothing changed');
        }

        // The same mode: the other settings are saved
        $this->updateSettings(OnlineDetectionMode::Off, videoEnabled: true);
        self::assertSame(['off', true], $this->detectionAndVideo());

        // Reset: the round waits for its start again - free to change
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new ResetRoundStopwatch(OnlineRoundsFixture::ROUND_ONLINE_SOLO, self::COMPETITION));
        $this->updateSettings(OnlineDetectionMode::On, videoEnabled: true);
        self::assertSame(['on', true], $this->detectionAndVideo());
    }

    private function setStopwatch(string $status, string $startedAt, null|string $stoppedAt): void
    {
        $this->database->executeStatement(
            'UPDATE competition_round SET stopwatch_status = :status, stopwatch_started_at = :startedAt, stopwatch_stopped_at = :stoppedAt WHERE id = :id',
            [
                'status' => $status,
                'startedAt' => TestClock::now()->modify($startedAt)->format('Y-m-d H:i:s'),
                'stoppedAt' => $stoppedAt === null ? null : TestClock::now()->modify($stoppedAt)->format('Y-m-d H:i:s'),
                'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            ],
        );
        // The handler reads the round as a new request would
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function updateSettings(OnlineDetectionMode $detectionMode, bool $videoEnabled): void
    {
        $this->messageBus->dispatch(new UpdateOnlineRoundSettings(
            roundId: OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            detectionMode: $detectionMode,
            videoEnabled: $videoEnabled,
            participantsSeeEachOther: false,
            studioEnabled: false,
            recordingEnabled: false,
            unfinishedMeasure: OnlineUnfinishedMeasure::PiecesLeft,
            missingPieceRule: OnlineMissingPieceRule::CompleteRequired,
        ));
    }

    /**
     * @return array{string, bool}
     */
    private function detectionAndVideo(): array
    {
        $row = $this->database->fetchAssociative('SELECT detection_mode, video_enabled FROM online_round WHERE id = :id', ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO]);
        self::assertIsArray($row);
        self::assertIsString($row['detection_mode']);

        return [$row['detection_mode'], (bool) $row['video_enabled']];
    }

    private function enable(string $roundId, string $competitionId = self::COMPETITION): int
    {
        $result = $this->messageBus->dispatch(new EnableOnlineRound($competitionId, $roundId, PlayerFixture::PLAYER_ADMIN))
            ->last(HandledStamp::class)?->getResult();
        self::assertIsInt($result);

        return $result;
    }

    private function generate(string $competitionId): int
    {
        $result = $this->messageBus->dispatch(new GenerateOnlineTokens($competitionId))->last(HandledStamp::class)?->getResult();
        self::assertIsInt($result);

        return $result;
    }

    private function addRound(string $roundId, string $name, string $category): void
    {
        $this->database->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category)
             VALUES (:id, :competition, :name, 45, " . TestClock::SQL_NOW . " + INTERVAL '30 days', :slug, :category)",
            ['id' => $roundId, 'competition' => self::COMPETITION, 'name' => $name, 'slug' => strtolower(str_replace(' ', '-', $name)), 'category' => $category],
        );
    }

    /**
     * A removed participant and one on the waitlist - neither competes, neither gets a link
     */
    private function addPeopleWhoDoNotCompete(): void
    {
        $this->database->executeStatement(
            "INSERT INTO competition_participant (id, name, competition_id, source, deleted_at) VALUES (:id, 'Rita Removed', :competition, 'imported', " . TestClock::SQL_NOW . ")",
            ['id' => self::REMOVED, 'competition' => self::COMPETITION],
        );
        $this->database->executeStatement(
            "INSERT INTO competition_participant (id, name, competition_id, source, registration_status, registered_at) VALUES (:id, 'Walter Waiting', :competition, 'self_joined', 'waitlisted', " . TestClock::SQL_NOW . ")",
            ['id' => self::WAITLISTED, 'competition' => self::COMPETITION],
        );
    }

    /**
     * @return array<string, null|string> participant id => their personal link's token
     */
    private function tokens(): array
    {
        /** @var array<string, null|string> $tokens */
        $tokens = $this->database->fetchAllKeyValue(
            'SELECT id, online_token FROM competition_participant WHERE competition_id = :competition ORDER BY id',
            ['competition' => self::COMPETITION],
        );

        return $tokens;
    }
}
