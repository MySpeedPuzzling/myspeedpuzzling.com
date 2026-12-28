<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetSuspiciousTimeCaseDetail;
use SpeedPuzzling\Web\Query\GetSuspiciousTimeComparisons;
use SpeedPuzzling\Web\Results\SuspiciousTimeCompared;
use SpeedPuzzling\Web\Results\SuspiciousTimeComparison;
use SpeedPuzzling\Web\Tests\DataFixtures\SuspiciousTimesFixture;
use SpeedPuzzling\Web\Tests\SuspiciousTimeQueueCases;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\SuspiciousTimeReasonCode;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * docs/features/suspicious-time-review.md, "Too slow: the others and the bar".
 */
final class GetSuspiciousTimeComparisonsTest extends KernelTestCase
{
    use SuspiciousTimeQueueCases;

    // Quiet Orchard, 520 pieces: Sam's 49:08:00 against a prediction of 1:00:00 is the raised time
    private const string RAISED_TIME = SuspiciousTimesFixture::TIME_STEADY_TYPO;
    private const string PUZZLE = SuspiciousTimesFixture::PUZZLE_ORCHARD;

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testEveryPersonIsMeasuredByWhatWasExpectedOfThem(): void
    {
        // Predicted 1:00:00 like the copied time: the first result counts, not a later one
        $this->solve(SuspiciousTimesFixture::PLAYER_EDITION, 14400, daysAgo: 30);
        $this->solve(SuspiciousTimesFixture::PLAYER_EDITION, 3600, daysAgo: 5);
        // No prediction: the usual time for 520 pieces × the puzzle's difficulty
        $this->baseline(SuspiciousTimesFixture::PLAYER_GROUP, 3000);
        $this->database->executeStatement(
            "INSERT INTO puzzle_difficulty (puzzle_id, difficulty_score, confidence, sample_size, computed_at) VALUES (:id, 2.0, 'high', 30, " . TestClock::SQL_NOW . ')
             ON CONFLICT (puzzle_id) DO UPDATE SET difficulty_score = 2.0, confidence = \'high\'',
            ['id' => self::PUZZLE],
        );
        $this->solve(SuspiciousTimesFixture::PLAYER_GROUP, 9000, predicted: false);
        // Neither: nothing to say about them. Not counting: no time at all
        $this->solve(SuspiciousTimesFixture::PLAYER_PARTNER, 90000, predicted: false);
        $this->solve(SuspiciousTimesFixture::PLAYER_FLAGGED, 90000, suspicious: true);

        $comparison = $this->comparison();

        self::assertSame(
            [
                ['Gina Group', 9000, 1.5, false],
                ['Eda Edition', 14400, 4.0, false],
                ['Sam Steady', SuspiciousTimesFixture::STEADY_TYPO_SECONDS, 49.1, true],
            ],
            array_map(static fn (SuspiciousTimeCompared $line): array => [$line->playerName, $line->seconds, round($line->ratio(), 1), $line->raised], $comparison->lines),
        );
        // One of the two others took more than 3×
        self::assertSame([1, 2, null], [$comparison->farSlower, $comparison->compared, $comparison->outOf]);
    }

    public function testAModeratorsNumbersHoldNothingOfAPrivatePlayer(): void
    {
        $this->solve(SuspiciousTimesFixture::PLAYER_EDITION, 14400);
        $this->solve(SuspiciousTimesFixture::PLAYER_GROUP, 18000);
        $this->database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => SuspiciousTimesFixture::PLAYER_GROUP]);

        $moderator = $this->comparison(isAdmin: false);
        self::assertSame(['Eda Edition', 'Sam Steady'], array_map(static fn (SuspiciousTimeCompared $line): null|string => $line->playerName, $moderator->lines));
        self::assertSame([1, 1], [$moderator->farSlower, $moderator->compared]);

        $admin = $this->comparison(isAdmin: true);
        self::assertSame([2, 2], [$admin->farSlower, $admin->compared]);
        self::assertTrue($admin->lines[1]->playerPrivate);
    }

    public function testNobodyElseToCompareWith(): void
    {
        $comparison = $this->comparison();

        self::assertSame(0, $comparison->compared);
        self::assertSame([], $comparison->lines);
    }

    public function testAFewOfManySpreadFromTheClosestToTheFurthest(): void
    {
        $people = array_map(self::person(...), range(1, 9));
        $raised = self::person(6, 'raised', raised: true);

        $comparison = SuspiciousTimeComparison::of($this->slowCase()->puzzlingType, [$raised], [...$people, self::person(1, 'raised')], 400, withRaisedLines: true);

        self::assertSame([1.0, 3.0, 5.0, 6.0, 7.0, 9.0], array_map(static fn (SuspiciousTimeCompared $line): float => $line->ratio(), $comparison->lines));
        // More than 3×: 4 to 9 - the raised person's own earlier result is not another person's
        self::assertSame([6, 9, 400], [$comparison->farSlower, $comparison->compared, $comparison->outOf]);
    }

    public function testAPopularPuzzleIsReadOnlyInPart(): void
    {
        $count = GetSuspiciousTimeComparisons::PEOPLE + 5;

        foreach (range(1, $count) as $number) {
            $playerId = Uuid::uuid7()->toString();
            $this->database->executeStatement(
                'INSERT INTO player SELECT (jsonb_populate_record(p, CAST(:columns AS jsonb))).* FROM player p WHERE p.id = :source',
                ['columns' => json_encode(['id' => $playerId, 'code' => 'many' . $number, 'user_id' => null, 'store_account_token' => null], JSON_THROW_ON_ERROR), 'source' => SuspiciousTimesFixture::PLAYER_EDITION],
            );
            $this->solve($playerId, 7200);
        }

        $comparison = $this->comparison();

        // Sam's own result is one of the people of the puzzle
        self::assertSame($count + 1, $comparison->outOf);
        self::assertGreaterThanOrEqual(GetSuspiciousTimeComparisons::PEOPLE - 1, $comparison->compared);
        self::assertLessThanOrEqual(GetSuspiciousTimeComparisons::PEOPLE, $comparison->compared);
        self::assertCount(SuspiciousTimeComparison::LINES + 1, $comparison->lines);
        // The same people after a reload, though everybody took equally long
        self::assertEquals($comparison, $this->comparison());
    }

    public function testTheSameFewWhateverTheOrderTheyAreReadIn(): void
    {
        $people = array_map(static fn (int $number): SuspiciousTimeCompared => self::person(2, 'person-' . $number), range(1, 9));
        $raised = [self::person(6, 'raised', raised: true)];
        $type = $this->slowCase()->puzzlingType;

        self::assertEquals(
            SuspiciousTimeComparison::of($type, $raised, $people, null, withRaisedLines: true),
            SuspiciousTimeComparison::of($type, $raised, array_reverse($people), null, withRaisedLines: true),
        );
    }

    public function testPairsAreComparedWithWhatMostPairsTake(): void
    {
        $raised = $this->raiseCopyOf(SuspiciousTimesFixture::TIME_SLOW_PAIR, [], trigger: SuspiciousTimeReasonCode::BelowSlowFloor, score: 12.0, expectedSeconds: 45000);
        // A pair of somebody else (45000 s is what most pairs take for 3000 pieces) - and a solo time that is no pair's
        $team = Uuid::uuid7()->toString();
        $this->database->executeStatement(
            'INSERT INTO puzzling_team (id, composition_key, size, created_at) VALUES (:id, :key, 2, ' . TestClock::SQL_NOW . ')',
            ['id' => $team, 'key' => sha1($team)],
        );
        $this->cloneSolvingTime(SuspiciousTimesFixture::TIME_SLOW_PAIR, ['player_id' => SuspiciousTimesFixture::PLAYER_EDITION, 'puzzling_team_id' => $team, 'seconds_to_solve' => 90000]);

        $case = self::getContainer()->get(GetSuspiciousTimeCaseDetail::class)->cards([$raised['caseId']], isAdmin: true)[0];
        $comparison = self::getContainer()->get(GetSuspiciousTimeComparisons::class)->of([$case], [], isAdmin: true)['cases'][$raised['caseId']];

        self::assertSame([['Eda Edition', 2.0], ['Pat Partner', 12.0]], array_map(
            static fn (SuspiciousTimeCompared $line): array => [$line->playerName, round($line->ratio(), 1)],
            $comparison->lines,
        ));
    }

    public function testThePuzzleCardListsOnlyTheOthers(): void
    {
        $this->solve(SuspiciousTimesFixture::PLAYER_EDITION, 14400);

        $comparisons = self::getContainer()->get(GetSuspiciousTimeComparisons::class)->of([], [$this->slowCase()], isAdmin: true);

        self::assertSame([], $comparisons['cases']);
        self::assertSame(['Eda Edition'], array_map(static fn (SuspiciousTimeCompared $line): null|string => $line->playerName, $comparisons['puzzles'][self::PUZZLE][0]->lines));
        self::assertSame(1, $comparisons['puzzles'][self::PUZZLE][0]->compared);
    }

    private function comparison(bool $isAdmin = true): SuspiciousTimeComparison
    {
        return self::getContainer()->get(GetSuspiciousTimeComparisons::class)->of([$this->slowCase()], [], $isAdmin)['cases'][SuspiciousTimesFixture::CASE_PENDING_SLOW];
    }

    private function slowCase(): \SpeedPuzzling\Web\Results\SuspiciousTimeCaseCard
    {
        return self::getContainer()->get(GetSuspiciousTimeCaseDetail::class)->cards([SuspiciousTimesFixture::CASE_PENDING_SLOW], isAdmin: true)[0];
    }

    private function solve(string $playerId, int $seconds, int $daysAgo = 20, bool $predicted = true, bool $suspicious = false): void
    {
        $this->cloneSolvingTime(self::RAISED_TIME, [
            'player_id' => $playerId,
            'seconds_to_solve' => $seconds,
            'days_ago' => $daysAgo,
            'predictable' => $predicted,
            'suspicious' => $suspicious,
        ]);
    }

    private function baseline(string $playerId, int $seconds): void
    {
        $this->database->executeStatement(
            "INSERT INTO player_baseline (id, player_id, pieces_count, baseline_seconds, qualifying_solves_count, computed_at, baseline_type) VALUES (:id, :playerId, 520, :seconds, 5, " . TestClock::SQL_NOW . ", 'direct')",
            ['id' => Uuid::uuid7()->toString(), 'playerId' => $playerId, 'seconds' => $seconds],
        );
    }

    private static function person(int $times, null|string $personId = null, bool $raised = false): SuspiciousTimeCompared
    {
        return new SuspiciousTimeCompared($personId ?? 'person-' . $times, 'player', null, 'code', false, $times * 1000, 1000, $raised);
    }
}
