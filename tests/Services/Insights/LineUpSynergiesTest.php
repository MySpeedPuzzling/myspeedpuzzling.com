<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Insights;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\FitGroupPredictionModel;
use SpeedPuzzling\Web\Repository\GroupPredictionFitRepository;
use SpeedPuzzling\Web\Results\Insights\LineUpSynergy;
use SpeedPuzzling\Web\Services\Insights\LineUpSynergies;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupForwardInputs;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupPredictionModel;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\GroupModelParameters;
use SpeedPuzzling\Web\Value\LineUp;
use SpeedPuzzling\Web\Value\SynergyVerdict;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Insights "How you do together" (docs/features/pair-team-predictions/README.md "As built (step 6)") on the fixtures'
 * pair PLAYER_REGULAR + PLAYER_PRIVATE (TIME_12 on PUZZLE_1000_01, TIME_41 on PUZZLE_1000_03; the fixtures have
 * REGULAR blocking PRIVATE - lifted where a test needs the pair). The synergy is exactly the one inside the forward
 * path's estimates (same state, same calculator), the rule part c × D ÷ R on an average puzzle; no number below 5
 * compared results, "early read" below κ, nothing with a guest; blocks either way, a private partner, a missing fit.
 */
final class LineUpSynergiesTest extends KernelTestCase
{
    private Connection $database;
    private DateTimeImmutable $now;
    private string $teamId;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->now = TestClock::now();
        $container->set(ClockInterface::class, new MockClock($this->now));
        $this->database = $container->get(Connection::class);

        /** @var PuzzleIntelligenceRecalculator $recalculator */
        $recalculator = $container->get(PuzzleIntelligenceRecalculator::class);
        $recalculator->recalculate();

        /** @var MessageBusInterface $bus */
        $bus = $container->get(MessageBusInterface::class);
        $bus->dispatch(new FitGroupPredictionModel());
        $container->get(EntityManagerInterface::class)->clear();

        $teamId = $this->database->fetchOne('SELECT CAST(puzzling_team_id AS text) FROM puzzle_solving_time WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_12]);
        self::assertIsString($teamId);
        $this->teamId = $teamId;
    }

    /**
     * The synergy = predictRow()->synergy of the forward path for the same line-up (any puzzle: it does not depend on
     * one); the rule part = c(pair, first try) ÷ R at the piece count they solve most (D = 1)
     */
    public function testTheSynergyIsTheOneInsideTheEstimatesAndTheRulePartIsTheMembersPaces(): void
    {
        $this->database->executeStatement('DELETE FROM user_block');
        $kappa = $this->parameters()->kappaKnown;
        $this->setTeamState(results: 8, weights: 2 * $kappa, residualSum: -0.1 * 2 * $kappa);

        $lineUp = $this->only(PlayerFixture::PLAYER_REGULAR);
        self::assertSame($this->teamId, $lineUp->teamId);
        self::assertSame(2, $lineUp->size);
        self::assertSame(1000, $lineUp->piecesCount);
        self::assertSame(8, $lineUp->resultsCompared);
        self::assertNotNull($lineUp->effect);
        self::assertFalse($lineUp->earlyRead, 'The line-up\'s own faded weight is above κ');

        /** @var GroupForwardInputs $forward */
        $forward = self::getContainer()->get(GroupForwardInputs::class);
        $built = $forward->build(PlayerFixture::PLAYER_REGULAR, [$this->pair()], [PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_500_01], $this->now);
        self::assertNotNull($built);
        [$parameters, $rows] = $built;
        self::assertNotSame([], $rows);

        foreach ($rows as $row) {
            $prediction = GroupPredictionModel::predictRow($parameters, $row['inputs'], withWindows: false);
            self::assertEqualsWithDelta($prediction->synergy, log(1.0 + $lineUp->effect), 1e-12, 'The same synergy as the puzzle page\'s estimate');

            if ($row['puzzleId'] === PuzzleFixture::PUZZLE_1000_01) {
                $expected = exp(GroupPredictionModel::firstTryCoordination($parameters, 2)) / $row['inputs']->rate;
                self::assertSame((int) round($expected), $lineUp->ruleSeconds);
            }
        }

        self::assertEquals($lineUp, $this->synergies()->forTeam(PlayerFixture::PLAYER_REGULAR, $this->teamId), 'The team\'s own page says the same');
        self::assertNull($this->synergies()->forTeam(PlayerFixture::PLAYER_ADMIN, $this->teamId), 'Somebody else\'s pair');

        // Mostly faster together than the paces: the verdict follows the number
        self::assertSame($lineUp->effect <= -LineUpSynergies::AS_EXPECTED ? SynergyVerdict::GreatMatch : ($lineUp->effect >= LineUpSynergies::AS_EXPECTED ? SynergyVerdict::FasterApart : SynergyVerdict::AsExpected), $lineUp->verdict);
    }

    public function testNoNumberBelowFiveComparedResultsAndAnEarlyReadBelowKappa(): void
    {
        $this->database->executeStatement('DELETE FROM user_block');
        $kappa = $this->parameters()->kappaKnown;

        $this->setTeamState(results: LineUpSynergies::MIN_RESULTS - 1, weights: 2 * $kappa, residualSum: -1.0);
        $thin = $this->only(PlayerFixture::PLAYER_REGULAR);
        self::assertSame(SynergyVerdict::NotSureYet, $thin->verdict);
        self::assertNull($thin->effect, 'Below 5 results the synergy is mostly the members\' offsets with other people - no number');
        self::assertNotNull($thin->ruleSeconds, 'What the paces predict needs no results together');

        $this->setTeamState(results: LineUpSynergies::MIN_RESULTS, weights: $kappa / 2, residualSum: -1.0);
        $early = $this->only(PlayerFixture::PLAYER_REGULAR);
        self::assertNotNull($early->effect);
        self::assertTrue($early->earlyRead);
    }

    public function testAGuestMeansNoSoloPaceAndNoNumbers(): void
    {
        $team = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            'INSERT INTO puzzling_team (id, composition_key, size, created_at, name) VALUES (:id, :key, 2, ' . TestClock::SQL_NOW . ', NULL)',
            ['id' => $team, 'key' => sha1($team)],
        );
        $this->database->executeStatement(
            'INSERT INTO puzzling_team_member (id, team_id, member_key, player_id, guest_name, position) VALUES (:a, :team, :ka, :player, NULL, 0), (:b, :team, :kb, NULL, :guest, 1)',
            ['a' => Uuid::uuid7()->toString(), 'b' => Uuid::uuid7()->toString(), 'team' => $team, 'ka' => PlayerFixture::PLAYER_ADMIN, 'kb' => 'guest:grandma', 'player' => PlayerFixture::PLAYER_ADMIN, 'guest' => 'Grandma'],
        );
        $this->database->executeStatement(
            "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, puzzling_type, puzzlers_count, puzzling_team_id)
            VALUES (:id, :player, :puzzle, 3000, " . TestClock::SQL_NOW . ", " . TestClock::SQL_NOW . ", true, true, 'duo', 2, :team)",
            ['id' => Uuid::uuid7()->toString(), 'player' => PlayerFixture::PLAYER_ADMIN, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'team' => $team],
        );

        $withGuest = array_values(array_filter($this->synergies()->forViewer(PlayerFixture::PLAYER_ADMIN)->all(), static fn (LineUpSynergy $lineUp): bool => $lineUp->teamId === $team));
        self::assertCount(1, $withGuest);
        self::assertSame(SynergyVerdict::NoSoloPace, $withGuest[0]->verdict);
        self::assertNull($withGuest[0]->effect);
        self::assertNull($withGuest[0]->ruleSeconds);
        self::assertSame('Grandma', $withGuest[0]->partners[0]->guestName);
        self::assertSame(1, $withGuest[0]->resultsTogether);
    }

    public function testTheLatestTogetherFirstAndTheArchivedOnesLast(): void
    {
        $viewer = PlayerFixture::PLAYER_ADMIN;
        $this->database->executeStatement('DELETE FROM puzzling_team_archive');
        $old = $this->pairWithGuest($viewer, 'Old guest', 400, results: 3);
        $new = $this->pairWithGuest($viewer, 'New guest', 0);
        $middle = $this->pairWithGuest($viewer, 'Middle guest', 200);
        $mine = [$old, $new, $middle];
        $order = fn (): array => array_values(array_intersect(array_map(static fn (LineUpSynergy $lineUp): string => $lineUp->teamId, $this->synergies()->forViewer($viewer)->pairs), $mine));

        self::assertSame([$new, $middle, $old], $order());

        $list = $this->synergies()->forViewer($viewer);
        $byTeam = array_column($list->pairs, null, 'teamId');
        self::assertSame($this->now->modify('-200 days')->format('Y-m-d'), $byTeam[$middle]->lastTogetherAt?->format('Y-m-d'));
        self::assertStringContainsString('Middle guest', $byTeam[$middle]->searchText());
        $most = $list->mostOften();
        self::assertNotNull($most);
        self::assertSame(max(0, ...array_map(static fn (LineUpSynergy $lineUp): int => $lineUp->resultsTogether, $list->all())), $most->resultsTogether);

        $this->database->executeStatement(
            'INSERT INTO puzzling_team_archive (id, team_id, player_id, archived_at) VALUES (:id, :team, :player, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'team' => $new, 'player' => $viewer],
        );
        self::assertSame([$middle, $old, $new], $order(), 'What the viewer archived comes last');
    }

    /**
     * "Set up a team": people who have no team together get the same rule part a pair that exists gets
     */
    public function testTheCombinedPaceOfPeopleIsTheRulePartOfTheirLineUp(): void
    {
        $this->database->executeStatement('DELETE FROM user_block');
        $lineUp = $this->only(PlayerFixture::PLAYER_REGULAR);
        $pair = [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE];

        self::assertNotNull($lineUp->ruleSeconds);
        self::assertSame($lineUp->ruleSeconds, $this->synergies()->combinedPace($pair, $lineUp->piecesCount));
        self::assertNull($this->synergies()->combinedPace([$pair[0]], 500), 'One person is no line-up');
        self::assertNull($this->synergies()->combinedPace([$pair[0], Uuid::uuid7()->toString()], 500), 'Somebody without a pace');

        $this->database->executeStatement('DELETE FROM group_prediction_member_state WHERE model_version = :v', ['v' => GroupPredictionModel::MODEL_VERSION]);
        self::assertNull($this->synergies()->combinedPace($pair, 500), 'A fit without its state: nothing');
    }

    public function testBlockedEitherWayLeftOutAndAPrivatePartnerHidden(): void
    {
        // The fixtures: REGULAR blocked PRIVATE - both sides see nothing of the pair
        self::assertSame([], $this->pairsOf(PlayerFixture::PLAYER_REGULAR), 'The viewer blocked a member');
        self::assertSame([], $this->pairsOf(PlayerFixture::PLAYER_PRIVATE), 'A member blocked the viewer');

        $this->database->executeStatement('DELETE FROM user_block');
        $lineUp = $this->only(PlayerFixture::PLAYER_REGULAR);
        $partner = $lineUp->partners[0];
        self::assertTrue($partner->hidden, 'PLAYER_PRIVATE is private and REGULAR is not on her allow list');
        self::assertNull($partner->playerId, 'Not even the id of a hidden partner');
        self::assertNull($partner->name);
        self::assertNull($partner->code);

        // She sees him: he is public
        $hers = $this->only(PlayerFixture::PLAYER_PRIVATE);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $hers->partners[0]->playerId);
    }

    public function testFailsClosedWithoutTheV2FitOrItsState(): void
    {
        $this->database->executeStatement('DELETE FROM user_block');
        self::assertCount(1, $this->pairsOf(PlayerFixture::PLAYER_REGULAR));

        $this->database->executeStatement('DELETE FROM group_prediction_member_state WHERE model_version = :v', ['v' => GroupPredictionModel::MODEL_VERSION]);
        self::assertTrue($this->synergies()->forViewer(PlayerFixture::PLAYER_REGULAR)->isEmpty(), 'A fit without its state: nothing');

        $this->database->executeStatement('DELETE FROM group_prediction_fit WHERE model_version = :v', ['v' => GroupPredictionModel::MODEL_VERSION]);
        self::assertTrue($this->synergies()->forViewer(PlayerFixture::PLAYER_REGULAR)->isEmpty(), 'No v2 fit: nothing, never v1');
    }

    public function testOneStatementHoweverManyPairsAndTeams(): void
    {
        $this->database->executeStatement('DELETE FROM user_block');

        /** @var DebugDataHolder $holder */
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();

        $list = $this->synergies()->forViewer(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($list->isEmpty());

        $queries = $holder->getData()['default'] ?? [];
        self::assertCount(1, is_array($queries) ? $queries : []);
    }

    private function pairWithGuest(string $playerId, string $guest, int $daysAgo, int $results = 1): string
    {
        $team = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            'INSERT INTO puzzling_team (id, composition_key, size, created_at, name) VALUES (:id, :key, 2, ' . TestClock::SQL_NOW . ', NULL)',
            ['id' => $team, 'key' => sha1($team)],
        );
        $this->database->executeStatement(
            'INSERT INTO puzzling_team_member (id, team_id, member_key, player_id, guest_name, position) VALUES (:a, :team, :ka, :player, NULL, 0), (:b, :team, :kb, NULL, :guest, 1)',
            ['a' => Uuid::uuid7()->toString(), 'b' => Uuid::uuid7()->toString(), 'team' => $team, 'ka' => $playerId, 'kb' => 'guest:' . $guest, 'player' => $playerId, 'guest' => $guest],
        );

        for ($i = 0; $i < $results; $i++) {
            $this->database->executeStatement(
                "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, puzzling_type, puzzlers_count, puzzling_team_id)
                VALUES (:id, :player, :puzzle, 3000, :at, :at, true, false, 'duo', 2, :team)",
                ['id' => Uuid::uuid7()->toString(), 'player' => $playerId, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'team' => $team, 'at' => $this->now->modify("-{$daysAgo} days")->format('Y-m-d H:i:s')],
            );
        }

        return $team;
    }

    /**
     * @return list<LineUpSynergy>
     */
    private function pairsOf(string $viewerId): array
    {
        return array_values(array_filter($this->synergies()->forViewer($viewerId)->pairs, fn (LineUpSynergy $lineUp): bool => $lineUp->teamId === $this->teamId));
    }

    private function only(string $viewerId): LineUpSynergy
    {
        $pairs = $this->pairsOf($viewerId);
        self::assertCount(1, $pairs);

        return $pairs[0];
    }

    private function setTeamState(int $results, float $weights, float $residualSum): void
    {
        $this->database->executeStatement(
            'UPDATE group_prediction_team_state SET results = :results, weight_sum = :weights, residual_sum = :sum WHERE model_version = :v AND team_id = :team',
            ['results' => $results, 'weights' => $weights, 'sum' => $residualSum, 'v' => GroupPredictionModel::MODEL_VERSION, 'team' => $this->teamId],
        );
    }

    private function parameters(): GroupModelParameters
    {
        /** @var GroupPredictionFitRepository $fits */
        $fits = self::getContainer()->get(GroupPredictionFitRepository::class);
        $fit = $fits->find(GroupPredictionModel::MODEL_VERSION);
        self::assertNotNull($fit);

        return $fit->parameters();
    }

    private function pair(): LineUp
    {
        return LineUp::create($this->teamId, [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE], 0, null, []);
    }

    private function synergies(): LineUpSynergies
    {
        /** @var LineUpSynergies $synergies */
        $synergies = self::getContainer()->get(LineUpSynergies::class);

        return $synergies;
    }
}
