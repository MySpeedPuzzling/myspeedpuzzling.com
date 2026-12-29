<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\Leagues;

use DateTimeImmutable;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\PuzzleCopyRefused;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Message\CopyRoundPuzzlesToNights;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Results\LeagueManage\PuzzleCopyNight;
use SpeedPuzzling\Web\Services\Leagues\PuzzleCopyNights;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Services\Leagues\PuzzlePlan\PuzzlePlanSeason;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\NightForPuzzles;
use SpeedPuzzling\Web\Value\PuzzleCopyEffect;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use SpeedPuzzling\Web\Value\RoundPuzzleSet;

/**
 * "Copy these puzzles to other nights" (docs/features/leagues/puzzle-plan.md "One night's puzzles on others"): which
 * nights may take them, what goes along, and that a refusal changes no night at all.
 */
final class CopyRoundPuzzlesToNightsHandlerTest extends LeagueHandlerTestCase
{
    private const string A = PuzzleFixture::PUZZLE_500_01;
    private const string B = PuzzleFixture::PUZZLE_500_02;
    private const string C = PuzzleFixture::PUZZLE_500_03;
    private const array OTHERS = [PuzzleFixture::PUZZLE_500_03, PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_05, PuzzleFixture::PUZZLE_300];

    private PuzzlePlanSeason $season;

    /** The night copied from: Monday of the first week, A B C, "pick 1" */
    private string $from;

    protected function setUp(): void
    {
        parent::setUp();
        $this->season = $this->season('Lantern Street Puzzle League');
        $this->from = $this->season->rounds['Monday'][1];
    }

    public function testOrderLabelsAndHowTheyAreSolvedGoAlongButNotUnboxed(): void
    {
        $empty = $this->season->rounds['Monday'][2];
        $other = $this->season->rounds['Tuesday'][1];
        $same = $this->season->rounds['Tuesday'][2];
        // C first, B has a label of its own; one puzzle of the night is unboxed
        $this->connection->executeStatement('UPDATE competition_round_puzzle SET position = 4 - position, label = CASE WHEN puzzle_id = :b THEN :label END, unboxed = puzzle_id = :b WHERE round_id = :round', ['b' => self::B, 'label' => 'Blue box', 'round' => $this->from]);
        // The other one picks 4 of its 4, C has a label there, the night is unboxed
        $this->connection->executeStatement("UPDATE competition_round_puzzle SET label = 'Old' WHERE round_id = :round AND puzzle_id = :c", ['round' => $other, 'c' => self::C]);
        $this->connection->executeStatement('UPDATE competition_round SET puzzles_to_solve = 4, unboxed = true WHERE id = :round', ['round' => $other]);

        $this->copy([$empty, $other]);

        foreach ([$empty, $other] as $roundId) {
            self::assertSame([[self::C, null], [self::B, 'Blue box'], [self::A, null]], $this->puzzlesOf($roundId));
            self::assertSame(['pick', 1], $this->formatOf($roundId));
            self::assertSame(0, $this->rows('SELECT COUNT(*) FROM competition_round_puzzle WHERE round_id = :round AND unboxed', ['round' => $roundId]));
        }

        self::assertSame([false, true], [$this->isUnboxed($empty), $this->isUnboxed($other)]);
        self::assertSame([], $this->puzzlesOf($same), 'Not ticked');
        self::assertSame(PuzzleCopyEffect::Nothing, $this->nights()[$empty]->effect);

        // One result for the round: that goes along as well
        $this->connection->executeStatement("UPDATE competition_round SET puzzle_format = 'total', puzzles_to_solve = NULL WHERE id = :round", ['round' => $this->from]);
        $this->clear();
        self::assertSame(PuzzleCopyEffect::Rearranges, $this->nights()[$empty]->effect);
        $this->copy([$empty]);
        self::assertSame(['total', null], $this->formatOf($empty));
        self::assertCount(3, $this->puzzlesOf($empty));
    }

    public function testOnlyNightsThatHaveNotBegunMayTakeThem(): void
    {
        $monday = $this->season->rounds['Monday'];
        $tuesday = $this->season->rounds['Tuesday'];
        $nights = $this->nights();

        self::assertSame([$tuesday[1], $monday[2], $tuesday[2], $monday[3], $tuesday[3], $monday[4], $tuesday[4]], array_keys($nights));
        self::assertSame([PuzzleCopyEffect::Replaces, PuzzleCopyEffect::Fills], [$nights[$tuesday[1]]->effect, $nights[$monday[2]]->effect]);
        self::assertSame(['Tuesday', ["Week\u{A0}1 · Late"], true], [$nights[$tuesday[1]]->place, $nights[$tuesday[1]]->lines, $nights[$tuesday[1]]->sameWeek]);
        self::assertFalse($nights[$tuesday[1]]->tickedAtFirst(), 'It would lose its puzzles');
        self::assertFalse($nights[$monday[2]]->tickedAtFirst(), 'Another week');

        // The clock runs, a countdown stands, timed online, a result is in
        $this->connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = :now WHERE id = :round", ['now' => TestClock::FROZEN_NOW, 'round' => $monday[2]]);
        $this->connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'scheduled', stopwatch_started_at = starts_at WHERE id = :round", ['round' => $tuesday[2]]);
        $this->connection->executeStatement(
            "INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule)
             VALUES (gen_uuid_v7(), :round, :now, 'off', false, false, false, false, 'left', 'complete_required')",
            ['round' => $monday[3], 'now' => TestClock::FROZEN_NOW],
        );
        $this->season->record('Late 1', 3, null, RoundEntryResult::didNotStart());
        // Later today still, and the start just passed; only the day known: the whole of it
        $this->connection->executeStatement("UPDATE competition_round SET starts_at = CAST(:now AS timestamp) + INTERVAL '1 hour' WHERE id = :round", ['now' => TestClock::FROZEN_NOW, 'round' => $monday[4]]);
        $this->connection->executeStatement("UPDATE competition_round SET starts_at = CAST(:now AS timestamp) - INTERVAL '1 hour' WHERE id = :round", ['now' => TestClock::FROZEN_NOW, 'round' => $tuesday[4]]);
        $this->connection->executeStatement("UPDATE competition_round SET results_first_published_at = :now WHERE id = :round", ['now' => TestClock::FROZEN_NOW, 'round' => $tuesday[1]]);

        self::assertSame([$monday[4]], array_keys($this->nights()));

        $this->connection->executeStatement('UPDATE competition_round SET start_time_known = false WHERE id = :round', ['round' => $tuesday[4]]);
        self::assertSame([$tuesday[4], $monday[4]], array_keys($this->nights()));

        // An event somebody else organises, and one that is online
        $this->connection->executeStatement('UPDATE competition SET added_by_player_id = :other, series_id = NULL WHERE id = :event', ['other' => PlayerFixture::PLAYER_REGULAR, 'event' => $this->season->events['Tuesday']]);
        self::getContainer()->get('services_resetter')->reset();
        self::assertSame([$monday[4]], array_keys($this->nights()));
        $this->connection->executeStatement('UPDATE competition SET is_online = true WHERE id = :event', ['event' => $this->season->events['Monday']]);
        $this->clear();
        self::assertSame([], $this->nights());
    }

    public function testANightOfTwoLeaguesReachesTheNightsOfBoth(): void
    {
        $second = $this->season('Harbour Lights Puzzle League');
        $this->connection->executeStatement(
            'INSERT INTO league_week_round (id, week_id, round_id, make_up) VALUES (gen_uuid_v7(), :week, :round, false), (gen_uuid_v7(), :week, :shared, false)',
            ['week' => $second->weeks[2], 'round' => $this->from, 'shared' => $this->season->rounds['Tuesday'][1]],
        );

        $nights = $this->nights();

        self::assertCount(7 + 8, $nights);
        self::assertSame(['Harbour Lights Puzzle League'], $nights[$second->rounds['Monday'][2]]->leagueNames);
        self::assertTrue($nights[$second->rounds['Monday'][2]]->sameWeek);
        self::assertFalse($nights[$second->rounds['Monday'][3]]->sameWeek);
        // Week 1 here and week 2 there, as the night copied from: together in both. One that shares only a week of the
        // second league stands in another week of the first: never ticked at first
        $this->connection->executeStatement('INSERT INTO league_week_round (id, week_id, round_id, make_up) VALUES (gen_uuid_v7(), :week, :shared, false)', ['week' => $second->weeks[2], 'shared' => $this->season->rounds['Monday'][2]]);
        $this->connection->executeStatement('DELETE FROM competition_round_puzzle WHERE round_id = :round', ['round' => $this->season->rounds['Tuesday'][1]]);
        $this->clear();
        $nights = $this->nights();
        self::assertTrue($nights[$this->season->rounds['Tuesday'][1]]->tickedAtFirst());
        self::assertSame([PuzzleCopyEffect::Fills, false], [$nights[$this->season->rounds['Monday'][2]]->effect, $nights[$this->season->rounds['Monday'][2]]->tickedAtFirst()]);
        // One row for a night of both
        self::assertEqualsCanonicalizing([$this->season->leagueId, $second->leagueId], $nights[$this->season->rounds['Tuesday'][1]]->leagueIds);
        self::assertEqualsCanonicalizing(["Lantern Street Puzzle League: Week\u{A0}1 · Late", "Harbour Lights Puzzle League: Week\u{A0}2"], $nights[$this->season->rounds['Tuesday'][1]]->lines);
    }

    public function testWhatChangedSinceThePageWasShownRefusesEveryNight(): void
    {
        $first = $this->season->rounds['Monday'][2];
        $second = $this->season->rounds['Monday'][3];
        $message = $this->message([$first, $second]);

        // Somebody added a puzzle to the second one
        $this->connection->executeStatement('INSERT INTO competition_round_puzzle (id, round_id, puzzle_id) VALUES (gen_uuid_v7(), :round, :puzzle)', ['round' => $second, 'puzzle' => self::A]);
        $this->assertRefused($message, PuzzleCopyRefused::CHANGED);
        self::assertSame([], $this->puzzlesOf($first));
        self::assertCount(1, $this->puzzlesOf($second));

        // The clock of the second one started
        $message = $this->message([$first, $second]);
        $this->connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = :now WHERE id = :round", ['now' => TestClock::FROZEN_NOW, 'round' => $second]);
        $this->assertRefused($message, PuzzleCopyRefused::CHANGED);

        // The puzzles copied from are others now
        $message = $this->message([$first]);
        $this->connection->executeStatement('DELETE FROM competition_round_puzzle WHERE round_id = :round AND puzzle_id = :puzzle', ['round' => $this->from, 'puzzle' => self::C]);
        $this->assertRefused($message, PuzzleCopyRefused::CHANGED);
        self::assertSame([], $this->puzzlesOf($first));

        // A night named with another event than its own: that one was not locked
        $message = new CopyRoundPuzzlesToNights($this->from, $this->season->events['Monday'], $this->signature(), [new NightForPuzzles($first, $this->season->events['Tuesday'], $this->nights()[$first]->puzzles->signature())], PlayerFixture::PLAYER_WITH_STRIPE);
        $this->assertRefused($message, PuzzleCopyRefused::CHANGED);
    }

    public function testAStillSecretPuzzleIsRefused(): void
    {
        $empty = $this->season->rounds['Monday'][2];
        $other = $this->season->rounds['Tuesday'][1];

        // On a ticked night, among those that would go
        $this->makeSecret($other, PuzzleFixture::PUZZLE_300);
        $refused = $this->assertRefused($this->message([$empty, $other]), PuzzleCopyRefused::SECRET_THERE);
        self::assertSame($other, $refused->roundId);
        self::assertNotNull($refused->puzzleName);
        self::assertSame([], $this->puzzlesOf($empty));
        self::assertCount(4, $this->puzzlesOf($other));

        // … one that stays there anyway does not matter
        $this->connection->executeStatement('UPDATE competition_round_puzzle SET hide_until_round_starts = false WHERE round_id = :round', ['round' => $other]);
        // On the night copied from
        $this->makeSecret($this->from, self::B);
        $refused = $this->assertRefused($this->message([$empty]), PuzzleCopyRefused::SECRET_HERE);
        self::assertSame($this->from, $refused->roundId);
    }

    /**
     * Refused by a nested message, once the first night was written already
     */
    public function testAPuzzleKeptByAnotherNightTakesBackTheNightsBefore(): void
    {
        // The night that keeps B has it already, so only the others are refused
        $keeps = $this->season->rounds['Tuesday'][3];
        $this->connection->executeStatement('INSERT INTO competition_round_puzzle (id, round_id, puzzle_id) SELECT gen_uuid_v7(), :round, puzzle_id FROM competition_round_puzzle WHERE round_id = :from', ['round' => $keeps, 'from' => $this->from]);
        $this->makeSecret($keeps, self::B);

        try {
            $this->copy([$keeps, $this->season->rounds['Monday'][2]]);
            self::fail('Copied a puzzle another night keeps secret.');
        } catch (PuzzleIsStillSecret $refused) {
            self::assertSame($keeps, $refused->keptBy?->roundId);
        }

        self::assertSame([], $this->puzzlesOf($this->season->rounds['Monday'][2]));
        self::assertSame(['total', null], $this->formatOf($keeps), 'It was the first one and had become "pick 1"');
    }

    public function testSomebodyElseMayNotCopy(): void
    {
        $message = $this->message([$this->season->rounds['Monday'][2]]);
        $this->expectException(LeagueAccessDenied::class);
        $this->messageBus->dispatch(new CopyRoundPuzzlesToNights($message->roundId, $message->competitionId, $message->seen, $message->nights, PlayerFixture::PLAYER_REGULAR));
    }

    private function season(string $name): PuzzlePlanSeason
    {
        return PuzzlePlanSeason::create(
            self::getContainer()->get('doctrine.orm.entity_manager'),
            PlayerFixture::PLAYER_WITH_STRIPE,
            new DateTimeImmutable('2026-10-20 00:00:00'),
            4,
            [
                'Monday' => ['teams' => ['Early 1'], 'division' => 'Early', 'puzzles' => [self::A, self::B, self::C]],
                'Tuesday' => ['teams' => ['Late 1'], 'division' => 'Late', 'day' => 1, 'puzzles' => self::OTHERS],
            ],
            [],
            onEveryNight: false,
            name: $name,
        );
    }

    /**
     * @return array<string, PuzzleCopyNight>
     */
    private function nights(): array
    {
        return self::getContainer()->get(PuzzleCopyNights::class)->of(self::getContainer()->get(CompetitionRoundRepository::class)->get($this->from), PlayerFixture::PLAYER_WITH_STRIPE);
    }

    private function signature(): string
    {
        return RoundPuzzleSet::ofRound(self::getContainer()->get(CompetitionRoundRepository::class)->get($this->from))->signature();
    }

    /**
     * @param non-empty-list<string> $roundIds
     */
    private function message(array $roundIds): CopyRoundPuzzlesToNights
    {
        $this->clear();
        $nights = $this->nights();

        return new CopyRoundPuzzlesToNights(
            $this->from,
            $this->season->events['Monday'],
            $this->signature(),
            array_map(static fn (string $id): NightForPuzzles => new NightForPuzzles($id, $nights[$id]->competitionId, $nights[$id]->puzzles->signature()), $roundIds),
            PlayerFixture::PLAYER_WITH_STRIPE,
        );
    }

    /**
     * @param non-empty-list<string> $roundIds
     */
    private function copy(array $roundIds): void
    {
        $this->messageBus->dispatch($this->message($roundIds));
        $this->clear();
    }

    private function assertRefused(CopyRoundPuzzlesToNights $message, string $reason): PuzzleCopyRefused
    {
        try {
            $this->messageBus->dispatch($message);
        } catch (PuzzleCopyRefused $refused) {
            self::assertSame($reason, $refused->reason);

            return $refused;
        }

        self::fail('Copied, though ' . $reason);
    }

    private function makeSecret(string $roundId, string $puzzleId): void
    {
        $this->connection->executeStatement("UPDATE competition_round_puzzle SET hide_until_round_starts = true, hide_mode = 'entirely' WHERE round_id = :round AND puzzle_id = :puzzle", ['round' => $roundId, 'puzzle' => $puzzleId]);
    }

    /**
     * @return list<array{string, null|string}> puzzle and its own label, in order
     */
    private function puzzlesOf(string $roundId): array
    {
        /** @var list<array{puzzle_id: string, label: null|string}> $rows */
        $rows = $this->connection->fetchAllAssociative('SELECT puzzle_id::text AS puzzle_id, label FROM competition_round_puzzle WHERE round_id = :round ORDER BY position NULLS LAST, id', ['round' => $roundId]);

        return array_map(static fn (array $row): array => [$row['puzzle_id'], $row['label']], $rows);
    }

    /**
     * @return array{string, null|int}
     */
    private function formatOf(string $roundId): array
    {
        /** @var array{puzzle_format: string, puzzles_to_solve: null|int} $row */
        $row = $this->connection->fetchAssociative('SELECT puzzle_format, puzzles_to_solve FROM competition_round WHERE id = :round', ['round' => $roundId]);

        return [$row['puzzle_format'], $row['puzzles_to_solve']];
    }

    private function isUnboxed(string $roundId): bool
    {
        return $this->connection->fetchOne('SELECT unboxed FROM competition_round WHERE id = :round', ['round' => $roundId]) === true;
    }
}
