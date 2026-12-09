<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Puzzled;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetYearRecapCommunityFacts;
use SpeedPuzzling\Web\Query\GetYearRecapFacts;
use SpeedPuzzling\Web\Services\Puzzled\PersonalityCalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use SpeedPuzzling\Web\Value\Puzzled\RankDistribution;
use SpeedPuzzling\Web\Value\PuzzledPersonality;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The PHP personality pick (PersonalityCalculator over the stored community snapshot and a player's stored habits)
 * must pick exactly what Postgres' percent_rank() ranking picks. The reference is written out here on purpose - its
 * own SQL, its own tie order and zero rule - never the production SQL (YearRecapPersonResults) or the enum it checks:
 * ~30 made-up players with ties, zero habits, a player without exact days, a team-only member, 4 and 5 solves, a
 * player whose two habits tie at the top, a stale member id in a team snapshot.
 */
final class PersonalityParityTest extends KernelTestCase
{
    private const int YEAR = 2023;

    /**
     * The fixed tie order of the personalities: an equal percentile goes to the earlier one. The Polisher
     * (`perfectionist`, once first) was dropped on 2026-12-09 - the others kept their order.
     */
    private const array TIE_ORDER = ['weekender', 'explorer', 'event_regular', 'no_peeking', 'team_player', 'zen', 'steady', 'marathoner'];

    /** A ratio of 0 ranks nobody: "never at an event" must not rank high in a year when most were not */
    private const array ZERO_RANKS_NOBODY = ['event_regular', 'team_player', 'marathoner', 'zen', 'no_peeking'];

    private string $tiePlayerId = '';

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testTheTieOrderAndTheZeroRuleAreFixed(): void
    {
        // Known to phpstan from the enum today - the point is to fail the day somebody reorders or adds a case
        // @phpstan-ignore staticMethod.alreadyNarrowedType
        self::assertSame(self::TIE_ORDER, array_column(PuzzledPersonality::cases(), 'value'));

        foreach (PuzzledPersonality::cases() as $personality) {
            self::assertSame(in_array($personality->value, self::ZERO_RANKS_NOBODY, true), $personality->zeroRanksNobody(), $personality->value);
        }
    }

    public function testThePhpPickIsTheSqlPick(): void
    {
        $playerIds = $this->seed();

        // Stored and read back like the real thing: through JSON
        $community = self::jsonRoundTrip(self::getContainer()->get(GetYearRecapCommunityFacts::class)->forYear(self::YEAR));
        $distributions = [];

        $storedHabits = $community['habits'];
        self::assertIsArray($storedHabits);

        foreach ($storedHabits as $habit => $stored) {
            self::assertIsArray($stored);
            $distributions[(string) $habit] = RankDistribution::fromArray($stored);
        }

        $sql = $this->sqlRanking();
        self::assertGreaterThanOrEqual(25, count($sql), 'players with 5+ solves');

        $calculator = self::getContainer()->get(PersonalityCalculator::class);
        $facts = self::getContainer()->get(GetYearRecapFacts::class);
        $picked = [];

        foreach ($playerIds as $playerId) {
            $payload = self::jsonRoundTrip($facts->forPlayer($playerId, self::YEAR));
            $solves = YearRecapSeeding::at($payload, 'counts', 'solves');
            $habits = $payload['habits'] ?? [];
            self::assertIsInt($solves);
            self::assertIsArray($habits);

            $personality = $habits === [] ? null : $calculator->pick($solves, $habits, $distributions);

            if (array_key_exists($playerId, $sql) === false) {
                self::assertNull($personality, 'a player with fewer than 5 solves has no personality');

                continue;
            }

            self::assertSame($sql[$playerId]['pick'], $personality?->value, 'player ' . $playerId);

            // Every habit's percentile, exactly
            foreach (PuzzledPersonality::cases() as $habit) {
                self::assertSame(
                    $sql[$playerId]['percentiles'][$habit->value],
                    $calculator->percentile($habit, self::number($habits[$habit->value] ?? null), $distributions[$habit->value]),
                    $habit->value . ' of ' . $playerId,
                );
            }

            $picked[$personality->value] = ($picked[$personality->value] ?? 0) + 1;
        }

        // The forced tie: two habits at the same top percentile, the earlier one wins
        $tie = $sql[$this->tiePlayerId];
        self::assertSame(1.0, $tie['percentiles']['weekender']);
        self::assertSame(1.0, $tie['percentiles']['no_peeking']);
        self::assertSame('weekender', $tie['pick']);

        // Never the dropped Polisher - not picked, not counted, no habit of it stored
        self::assertArrayNotHasKey('perfectionist', $storedHabits);

        // The community's counts are exactly the reference's picks
        $expected = array_count_values(array_column($sql, 'pick'));
        $stored = YearRecapSeeding::at($community, 'personalities');
        self::assertIsArray($stored);
        ksort($expected);
        ksort($stored);
        self::assertSame($expected, $stored);

        self::assertGreaterThanOrEqual(4, count($picked), 'the seed spreads over several personalities');
    }

    /**
     * @return list<string>
     */
    private function seed(): array
    {
        mt_srand(2026);

        $brands = [];

        foreach (['Alpha', 'Beta', 'Gamma', 'Delta'] as $brand) {
            $brands[] = $id = Uuid::uuid7()->toString();
            $this->database->executeStatement('INSERT INTO manufacturer (id, name, approved) VALUES (:id, :name, true)', ['id' => $id, 'name' => 'Recap ' . $brand]);
        }

        $puzzles = [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1500_02, PuzzleFixture::PUZZLE_2000];

        foreach ($brands as $index => $brandId) {
            $puzzles[] = YearRecapSeeding::puzzle($this->database, [500, 1000, 300, 3000][$index], $brandId);
        }

        $players = [];

        for ($i = 0; $i < 30; $i++) {
            $players[] = YearRecapSeeding::player($this->database, 'recapparity' . $i);
        }

        foreach ($players as $index => $playerId) {
            // Players 0 and 1: 4 and 5 solves; 2: no exact day at all; 3: identical to 4 (ties); the rest random
            $solves = match ($index) {
                0 => 4,
                1 => 5,
                default => mt_rand(5, 16),
            };

            for ($n = 0; $n < $solves; $n++) {
                $style = $index === 4 ? 3 : $index;
                $day = sprintf('2023-%02d-%02d 12:00:00', $index === 2 ? mt_rand(1, 12) : mt_rand(1, 12), $index === 2 ? 1 : mt_rand(1, 28));

                YearRecapSeeding::result(
                    $this->database,
                    $playerId,
                    $style === 3 ? PuzzleFixture::PUZZLE_500_01 : $puzzles[mt_rand(0, count($puzzles) - 1)],
                    $style === 3 ? '2023-03-0' . ($n % 9 + 1) . ' 12:00:00' : $day,
                    seconds: $style !== 3 && mt_rand(0, 5) === 0 ? null : 3000,
                    team: $style !== 3 && mt_rand(0, 6) === 0 ? [$players[($index + 7) % 30]] : null,
                    firstAttempt: $style === 3 || mt_rand(0, 2) > 0,
                    unboxed: $style !== 3 && mt_rand(0, 9) === 0,
                    competitionId: $style !== 3 && mt_rand(0, 7) === 0 ? CompetitionFixture::COMPETITION_WJPC_2024 : null,
                    precision: $index === 2 ? 'month' : null,
                );
            }
        }

        // A member who only ever puzzled in someone else's team
        $teamOnly = YearRecapSeeding::player($this->database, 'recapparityteam');

        for ($n = 0; $n < 6; $n++) {
            YearRecapSeeding::result($this->database, $players[5], PuzzleFixture::PUZZLE_1000_01, sprintf('2023-08-%02d 12:00:00', $n + 1), team: [$teamOnly], firstAttempt: true);
        }

        $players[] = $teamOnly;

        // Two habits tied at the top: only on weekends (weekender 1.0) and always unboxed (no_peeking 1.0, later in
        // the order); one puzzle, one month, solo, timed, 500 pieces - nothing else high
        $this->tiePlayerId = YearRecapSeeding::player($this->database, 'recapparitytie');

        foreach (['2023-09-02', '2023-09-03', '2023-09-09', '2023-09-10', '2023-09-16', '2023-09-17'] as $saturdayOrSunday) {
            YearRecapSeeding::result($this->database, $this->tiePlayerId, PuzzleFixture::PUZZLE_500_01, $saturdayOrSunday . ' 12:00:00', seconds: 3000, unboxed: true);
        }

        $players[] = $this->tiePlayerId;

        // Imported event results: solves, never a clock - out of the zen share
        foreach ([8, 9, 10] as $index) {
            for ($n = 0; $n < 3; $n++) {
                YearRecapSeeding::result($this->database, $players[$index], PuzzleFixture::PUZZLE_1000_02, sprintf('2023-11-%02d 12:00:00', $n + 1), seconds: $n === 0 ? null : 4000, competitionId: CompetitionFixture::COMPETITION_WJPC_2024, createdVia: 'event_import');
            }
        }

        // A team snapshot keeping the id of an account that no longer exists: no person of the distributions
        $gone = Uuid::uuid7()->toString();

        for ($n = 0; $n < 6; $n++) {
            YearRecapSeeding::result($this->database, $players[6], PuzzleFixture::PUZZLE_500_02, sprintf('2023-10-%02d 12:00:00', $n + 1), team: [$gone]);
        }

        return $players;
    }

    /**
     * The reference ranking, written out: the person-results of the year (own rows + every existing registered member
     * of a pair/team), the eight habits of everybody with 5+ solves (rounded to 6 decimals, as stored), percent_rank()
     * per habit with the zero rule, the best percentile picked in TIE_ORDER.
     *
     * @return array<string, array{pick: string, percentiles: array<string, float>}>
     */
    private function sqlRanking(): array
    {
        $percentiles = [];
        $choices = [];

        foreach (self::TIE_ORDER as $order => $habit) {
            $rank = "percent_rank() OVER (ORDER BY h.{$habit})";
            $percentiles[] = in_array($habit, self::ZERO_RANKS_NOBODY, true)
                ? "CASE WHEN h.{$habit} > 0 THEN {$rank} ELSE 0 END AS p_{$habit}"
                : "{$rank} AS p_{$habit}";
            $choices[] = "('{$habit}', pr.p_{$habit}, {$order})";
        }

        $percentileList = implode(', ', $percentiles);
        $choiceList = implode(', ', $choices);
        $columns = implode(', ', array_map(static fn (string $habit): string => 'pr.p_' . $habit, self::TIE_ORDER));
        $filters = "pst.suspicious = false
            AND COALESCE(pst.finished_at, pst.tracked_at) >= '2023-01-01'
            AND COALESCE(pst.finished_at, pst.tracked_at) < '2024-01-01'
            AND (p.hide_until IS NULL OR p.hide_until <= '2026-10-14 12:00:00')";
        $fields = 'pst.first_attempt, pst.unboxed, pst.puzzling_type, pst.competition_id, pst.competition_series_id,
            pst.seconds_to_solve, pst.relay_result_id, pst.created_via, pst.pieces_placed, pst.finished_at_precision,
            COALESCE(pst.finished_at, pst.tracked_at) AS solved_on, p.manufacturer_id, p.pieces_count';

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->database->executeQuery(
            "WITH person_results AS (
                SELECT pst.player_id AS person_id, {$fields}
                FROM puzzle_solving_time pst
                JOIN puzzle p ON p.id = pst.puzzle_id
                WHERE pst.player_id IS NOT NULL AND {$filters}
                UNION ALL
                SELECT member_player.id AS person_id, {$fields}
                FROM puzzle_solving_time pst
                JOIN puzzle p ON p.id = pst.puzzle_id
                CROSS JOIN LATERAL json_array_elements(pst.team -> 'puzzlers') AS member
                JOIN player member_player ON member_player.id::text = member ->> 'player_id'
                WHERE member_player.id IS DISTINCT FROM pst.player_id AND {$filters}
            ),
            h AS (
                SELECT
                    person_id,
                    COALESCE(ROUND(AVG(CASE WHEN EXTRACT(ISODOW FROM solved_on) IN (6, 7) THEN 1 ELSE 0 END) FILTER (WHERE finished_at_precision IS NULL), 6), 0) AS weekender,
                    ROUND(COUNT(DISTINCT manufacturer_id)::numeric / SQRT(COUNT(*)::numeric), 6) AS explorer,
                    ROUND(AVG(CASE WHEN competition_id IS NOT NULL OR competition_series_id IS NOT NULL THEN 1 ELSE 0 END), 6) AS event_regular,
                    ROUND(AVG(CASE WHEN unboxed THEN 1 ELSE 0 END), 6) AS no_peeking,
                    ROUND(AVG(CASE WHEN puzzling_type = 'solo' THEN 0 ELSE 1 END), 6) AS team_player,
                    COALESCE(ROUND(AVG(CASE WHEN seconds_to_solve IS NULL AND relay_result_id IS NULL THEN 1 ELSE 0 END) FILTER (WHERE created_via IS DISTINCT FROM 'event_import'), 6), 0) AS zen,
                    COUNT(DISTINCT DATE_TRUNC('month', solved_on)) FILTER (WHERE finished_at_precision IS DISTINCT FROM 'year') AS steady,
                    ROUND(AVG(CASE WHEN pieces_count >= 1000 THEN 1 ELSE 0 END), 6) AS marathoner
                FROM person_results
                WHERE pieces_placed IS NULL
                GROUP BY person_id
                HAVING COUNT(*) >= 5
            ),
            pr AS (SELECT h.person_id, {$percentileList} FROM h)
            SELECT pr.person_id, {$columns},
                (SELECT v.k FROM (VALUES {$choiceList}) AS v(k, s, o) ORDER BY v.s DESC, v.o LIMIT 1) AS pick
            FROM pr",
        )->fetchAllAssociative();

        $ranking = [];

        foreach ($rows as $row) {
            $personalityPercentiles = [];

            foreach (self::TIE_ORDER as $habit) {
                $personalityPercentiles[$habit] = self::number($row['p_' . $habit]);
            }

            assert(is_string($row['person_id']) && is_string($row['pick']));
            $ranking[$row['person_id']] = ['pick' => $row['pick'], 'percentiles' => $personalityPercentiles];
        }

        return $ranking;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function jsonRoundTrip(array $data): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(json_encode($data, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return $decoded;
    }

    private static function number(mixed $value): float
    {
        assert(is_numeric($value));

        return (float) $value;
    }
}
