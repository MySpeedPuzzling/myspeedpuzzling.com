<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions\Profile;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Message\AddOnlineResultToProfile;
use SpeedPuzzling\Web\Message\AnswerOnlineResultWindow;
use SpeedPuzzling\Web\Message\AutoConfirmOnlineFinish;
use SpeedPuzzling\Web\Message\ChangeOnlineResultToProfile;
use SpeedPuzzling\Web\Repository\OnlineProfileResultRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OnlineCompetitions\PairsAndTeams\OnlineTeamSeeding;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\OnlineConfirmation;
use SpeedPuzzling\Web\Value\OnlineProfileResultStatus;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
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

    private Connection $connection;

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

    public function testNothingWithoutTheSwitchForAGuestOrWhileTheEventIsADraft(): void
    {
        $this->officialResult(OnlineRoundsFixture::ENTRY_CONNECTED, RoundEntryResult::finished(10800));
        $this->officialResult(OnlineRoundsFixture::ENTRY_ANONYMOUS, RoundEntryResult::finished(11000));

        // Draft: nothing yet, even with the switch on
        $this->switchOn(self::OLIVIA);
        $this->profile(self::OLIVIA);
        self::assertSame([], $this->timesOf(self::OLIVIA_PLAYER));

        // Public, switch never answered (null) or off: nothing
        $this->publishEvent();
        $this->connection->executeStatement('UPDATE competition_participant SET online_result_to_profile = NULL WHERE id = :id', ['id' => self::OLIVIA]);
        $this->profile(self::OLIVIA);
        $this->bus()->dispatch(new ChangeOnlineResultToProfile(self::COMPETITION, self::OLIVIA, false));
        $this->entityManager()->clear();
        $this->profile(self::OLIVIA);
        self::assertSame([], $this->timesOf(self::OLIVIA_PLAYER));

        // A guest (no account) with the switch on: nothing, nothing recorded
        $this->switchOn(self::ARTHUR);
        $this->profile(self::ARTHUR);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM online_profile_result'));

        // On again through the switch: it follows at once
        $this->bus()->dispatch(new ChangeOnlineResultToProfile(self::COMPETITION, self::OLIVIA, true));
        $this->entityManager()->clear();
        $queued = $this->queuedProfileMessages();
        self::assertNotEmpty($queued);
        $this->handle($queued[0]);
        self::assertCount(1, $this->timesOf(self::OLIVIA_PLAYER));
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
        self::assertSame($revealsAt->format('Y-m-d H:i'), substr((string) $hidden[0]['release_at'], 0, 16));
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
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM solving_time_graveyard WHERE solving_time_id = :id', ['id' => $first[0]['id']]));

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
             VALUES (:id, 12001, :player, :puzzle, NOW(), false, false, false, :round, false, false)",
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
        $this->link_($olivia['participantId'], PlayerFixture::PLAYER_REGULAR);
        $this->link_($mike['participantId'], PlayerFixture::PLAYER_WITH_FAVORITES);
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
        $group = json_decode((string) $times[0]['team'], true);
        self::assertIsArray($group);
        $puzzlers = $group['puzzlers'] ?? [];
        self::assertIsArray($puzzlers);
        $ids = array_map(static fn (mixed $p): mixed => is_array($p) ? $p['player_id'] ?? null : null, $puzzlers);
        $names = array_map(static fn (mixed $p): mixed => is_array($p) ? $p['player_name'] ?? null : null, $puzzlers);
        self::assertContains(strtolower(PlayerFixture::PLAYER_WITH_FAVORITES), $ids, 'Mike by his code');
        self::assertContains('Gina Guest', $names, 'a guest by the name on the list');

        // The partner's own message: nothing twice
        $this->handle(new AddOnlineResultToProfile($team['roundId'], $mike['participantId']));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM puzzle_solving_time WHERE competition_round_id = :round', ['round' => $team['roundId']]));
    }

    private function link_(string $participantId, string $playerId): void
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
     * @return list<array{id: string, seconds_to_solve: null|int, created_via: null|string, competition_round_id: null|string, first_attempt: bool, team: null|string, finished_puzzle_photo: null|string}>
     */
    private function timesOf(string $playerId, string $puzzleId = PuzzleFixture::PUZZLE_3000): array
    {
        /** @var list<array{id: string, seconds_to_solve: null|int, created_via: null|string, competition_round_id: null|string, first_attempt: bool, team: null|string, finished_puzzle_photo: null|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, seconds_to_solve, created_via, competition_round_id, first_attempt, team, finished_puzzle_photo FROM puzzle_solving_time WHERE player_id = :player AND puzzle_id = :puzzle ORDER BY tracked_at',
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
