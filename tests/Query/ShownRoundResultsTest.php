<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Query\GetEditionRounds;
use SpeedPuzzling\Web\Query\GetEventOccurrences;
use SpeedPuzzling\Web\Query\GetPublishedRoundResults;
use SpeedPuzzling\Web\Query\GetRoundResults;
use SpeedPuzzling\Web\Results\EventOccurrence;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Tests\TrackerlessTimeSeeding;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "48 results" on a past event's line is the number its rounds' pages list ({@see ShownRoundResults}) - counted in one
 * statement for the whole events page, compared here with what the pages themselves read.
 */
final class ShownRoundResultsTest extends KernelTestCase
{
    use TrackerlessTimeSeeding;

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testEveryEventsNumberIsWhatItsRoundPagesList(): void
    {
        $counted = 0;

        foreach (self::getContainer()->get(GetEventOccurrences::class)->all(false) as $occurrence) {
            foreach ($occurrence->rounds as $round) {
                self::assertContains($round->resultsCount, [0, $this->onThePage($occurrence->competitionId, $round->id, null)], $occurrence->name . ', ' . $round->name);
                $counted += $round->resultsCount;
            }
        }

        self::assertGreaterThan(5, $counted);
    }

    public function testOnlyTheResultsThePageListsCount(): void
    {
        // Two public times; the third is a private player's (GetRoundResultsTest)
        $this->assertCounted(2);

        // The second time of the same person on the same puzzle, and one that needs verification
        $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID);
        $this->assertCounted(2);
        $unverified = $this->addTime(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID);
        $this->assertCounted(3);
        $this->database->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE id = :id', ['id' => $unverified]);
        $this->assertCounted(2);

        // A pair counts once, however private one of them is - not when both are
        $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, ['#' . $this->codeOf(PlayerFixture::PLAYER_PRIVATE)]);
        $this->assertCounted(3);
        $this->database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        $this->assertCounted(1);
    }

    public function testAResultWaitingForItsMomentIsNotCounted(): void
    {
        $this->database->executeStatement(
            "INSERT INTO hidden_result (id, member_player_ids, kind, payload, release_at, status, created_at, player_id, puzzle_id, release_round_id) VALUES (:id, '[]', 'time', '{}', " . TestClock::SQL_NOW . " + INTERVAL '3 days', 'waiting', " . TestClock::SQL_NOW . ', :player, :puzzle, :round)',
            ['id' => Uuid::uuid7()->toString(), 'player' => PlayerFixture::PLAYER_WITH_STRIPE, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'round' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION],
        );

        $this->assertCounted(2);
    }

    public function testBlockedPlayersAreNotCountedForWhoBlockedThem(): void
    {
        $this->addTime(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, ['#' . $this->codeOf(PlayerFixture::PLAYER_ADMIN)]);
        $this->block(PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN);

        $this->assertCounted(3);
        $this->assertCounted(1, PlayerFixture::PLAYER_REGULAR);
        $this->assertCounted(3, PlayerFixture::PLAYER_WITH_STRIPE);
    }

    public function testThePublishedOfficialResultsCountWithoutThoseOfBlockedPlayers(): void
    {
        $cup = OfficialResultsFixture::COMPETITION_RESULTS_CUP;
        $pairs = OfficialResultsFixture::ROUND_PAIRS;
        self::assertSame(0, $this->counted($cup, $pairs), 'not published');

        $this->database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $pairs]);
        $this->block(PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_PRIVATE);

        self::assertSame(3, $this->counted($cup, $pairs));
        self::assertSame(4, $this->counted($cup, OfficialResultsFixture::ROUND_GROUP_A));
        self::assertSame(3, $this->onThePage($cup, $pairs, null));

        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertSame(2, $this->counted($cup, $pairs));
        self::assertSame(2, $this->onThePage($cup, $pairs, PlayerFixture::PLAYER_WITH_STRIPE));

        foreach ([OfficialResultsFixture::ROUND_GROUP_A, $pairs] as $round) {
            self::assertSame($this->onThePage($cup, $round, PlayerFixture::PLAYER_WITH_STRIPE), $this->counted($cup, $round));
        }
    }

    public function testOfTheOfficialResultsAndTheAddedTimesTheLongerListCounts(): void
    {
        $competitionId = CompetitionFixture::COMPETITION_WJPC_2024;
        $roundId = CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION;
        $this->assertCounted(2);
        $this->addOfficialResults(3);
        $this->database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $roundId]);

        // Two of the three also added their time: three people, not five
        self::assertSame(3, $this->counted($competitionId, $roundId));

        // The organiser published only a few of those who took part
        foreach ([PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID] as $userId) {
            $this->addTime($userId);
        }
        $this->addTime(PlayerFixture::PLAYER_REGULAR_USER_ID, ['#' . $this->codeOf(PlayerFixture::PLAYER_PRIVATE)]);
        $this->assertCounted(5);
    }

    public function testImportedTeamsCountEachAndARelayTeamOnce(): void
    {
        $puzzles = [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02];
        $round = $this->seedTrackerlessEvent($puzzles[0], category: RoundCategory::Team, secondPuzzleId: $puzzles[1]);
        $this->seedTrackerlessRelay($round, $puzzles, 'Corner Kids', 7200);
        $this->seedTrackerlessRelay($round, $puzzles, 'Edge Cases', 7500);
        $this->seedTrackerlessTime($round, $puzzles[0], 'Quiet Pieces', 3000);
        $this->seedTrackerlessTime($round, $puzzles[0], 'Loud Pieces', 3100);
        $competitionId = $round->competition->id->toString();

        self::assertSame(4, $this->counted($competitionId, $round->id->toString()));
        self::assertSame(4, $this->onThePage($competitionId, $round->id->toString(), null));

        // No page of its own to list them, or a puzzle still secret there: only the word "Results"
        $this->database->executeStatement('UPDATE competition_round SET slug = NULL WHERE id = :id', ['id' => $round->id->toString()]);
        self::assertSame(0, $this->counted($competitionId, $round->id->toString()));
        $this->database->executeStatement("UPDATE competition_round SET slug = 'teams' WHERE id = :id", ['id' => $round->id->toString()]);
        $this->database->executeStatement('UPDATE puzzle SET hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE id = :id", ['id' => $puzzles[1]]);
        self::assertSame(0, $this->counted($competitionId, $round->id->toString()));
    }

    private function assertCounted(int $expected, null|string $viewerId = null): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $viewerId !== null ? TestingViewer::signIn(self::getContainer(), $viewerId) : TestingViewer::signOut(self::getContainer());

        $competitionId = CompetitionFixture::COMPETITION_WJPC_2024;
        $roundId = CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION;

        self::assertSame($expected, $this->onThePage($competitionId, $roundId, $viewerId), 'the page');
        self::assertSame($expected, $this->counted($competitionId, $roundId), 'the line');
    }

    private function counted(string $competitionId, string $roundId): int
    {
        $rounds = array_merge(...array_map(
            static fn (EventOccurrence $occurrence): array => $occurrence->competitionId === $competitionId ? $occurrence->rounds : [],
            self::getContainer()->get(GetEventOccurrences::class)->all(false),
        ));

        foreach ($rounds as $round) {
            if ($round->id === $roundId) {
                return $round->resultsCount;
            }
        }

        self::fail('No such round on the events page');
    }

    private function onThePage(string $competitionId, string $roundId, null|string $viewerId): int
    {
        foreach (self::getContainer()->get(GetEditionRounds::class)->forCompetition($competitionId) as $round) {
            if ($round->id === $roundId) {
                [$perPuzzle, $relays] = self::getContainer()->get(GetRoundResults::class)->forRoundWithRelays($round, $viewerId);
                $official = self::getContainer()->get(GetPublishedRoundResults::class)->forRound($round, $viewerId);

                // Two lists with many of the same people: the longer one
                return max(array_sum(array_map('count', $perPuzzle)) + count($relays), count($official->entries ?? []));
            }
        }

        self::fail('No such round');
    }

    private function addOfficialResults(int $people): void
    {
        for ($i = 1; $i <= $people; $i++) {
            $participantId = Uuid::uuid7()->toString();
            $this->database->executeStatement(
                "INSERT INTO competition_participant (id, name, competition_id, source) VALUES (:id, :name, :competition, 'imported')",
                ['id' => $participantId, 'name' => 'Olga Official ' . $i, 'competition' => CompetitionFixture::COMPETITION_WJPC_2024],
            );
            $this->database->executeStatement(
                'INSERT INTO competition_participant_round (id, participant_id, round_id, result_seconds, result_did_not_start) VALUES (:id, :participant, :round, :seconds, false)',
                ['id' => Uuid::uuid7()->toString(), 'participant' => $participantId, 'round' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, 'seconds' => 2000 + $i],
            );
        }
    }

    /**
     * @param list<string> $groupPlayers
     */
    private function addTime(string $userId, array $groupPlayers = []): string
    {
        $timeId = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: $userId,
            puzzleId: PuzzleFixture::PUZZLE_500_01,
            competitionId: CompetitionFixture::COMPETITION_WJPC_2024,
            time: '00:50:00',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: $groupPlayers,
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
        ));
        // Whichever round the form would have found
        $this->database->executeStatement(
            'UPDATE puzzle_solving_time SET competition_round_id = :round WHERE id = :id',
            ['round' => CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION, 'id' => $timeId->toString()],
        );

        return $timeId->toString();
    }

    private function codeOf(string $playerId): string
    {
        $code = $this->database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $playerId]);
        self::assertIsString($code);

        return $code;
    }

    private function block(string $blockerId, string $blockedId): void
    {
        $this->database->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $blockerId, 'blocked' => $blockedId],
        );
    }
}
