<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\PuzzlePlan;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeaguePlannedPuzzle;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Query\GetLeaguePublicHead;
use SpeedPuzzling\Web\Results\League\LeaguePlanTeamsView;
use SpeedPuzzling\Web\Results\League\LeagueTeamPuzzle;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanReader;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeagueTeamPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\League\LeaguePlanVisibility;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Which puzzle of the plan a team's own player sees now (docs/features/leagues/puzzle-plan.md "Who sees the plan"):
 * LeagueTeamPuzzles and the rule behind it, TeamPuzzlesNow. The clock stands at 2026-10-14 12:00 UTC (a Wednesday, 07:00
 * in Chicago, where the nights are). What the pages do with it: LeagueYourPuzzleTest.
 */
final class LeagueTeamPuzzlesTest extends KernelTestCase
{
    private const string A = PuzzleFixture::PUZZLE_500_01;
    private const string B = PuzzleFixture::PUZZLE_500_02;
    private const string C = PuzzleFixture::PUZZLE_500_03;
    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;
    private const string NOW = '2026-10-14 12:00:00';

    private EntityManagerInterface $entityManager;
    private Connection $database;

    protected function setUp(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    /**
     * @return iterable<string, array{string, LeaguePlanVisibility, null|array{int, string}}>
     */
    public static function nights(): iterable
    {
        $later = '2026-10-14 12:00:01';
        yield 'organisers only, before the first night' => [$later, LeaguePlanVisibility::Organisers, null];
        yield 'organisers only, on the night' => [self::NOW, LeaguePlanVisibility::Organisers, null];
        yield 'when it starts: a second before' => [$later, LeaguePlanVisibility::NightStart, null];
        yield 'when it starts: at the start' => [self::NOW, LeaguePlanVisibility::NightStart, [1, self::A]];
        yield 'when it starts: no results after three days' => ['2026-10-11 12:00:00', LeaguePlanVisibility::NightStart, [1, self::A]];
        yield 'when it starts: the next night took over' => ['2026-10-07 12:00:00', LeaguePlanVisibility::NightStart, [2, self::B]];
        yield 'before the night: weeks ahead' => ['2026-11-20 12:00:00', LeaguePlanVisibility::BeforeNight, [1, self::A]];
        yield 'before the night: on the night' => ['2026-10-14 06:00:00', LeaguePlanVisibility::BeforeNight, [1, self::A]];
        // The day after in Chicago
        yield 'before the night: the day is over, the next one' => ['2026-10-14 04:00:00', LeaguePlanVisibility::BeforeNight, [2, self::B]];
        yield 'before the night: after the last one' => ['2026-09-20 12:00:00', LeaguePlanVisibility::BeforeNight, [3, self::C]];
    }

    /**
     * @param null|array{int, string} $expected week, puzzle
     */
    #[DataProvider('nights')]
    public function testOneNightAtItsTime(string $firstNight, LeaguePlanVisibility $visibility, null|array $expected): void
    {
        $season = $this->season(['Monday' => ['teams' => ['Amber Owls', 'Birch Street']]], new DateTimeImmutable($firstNight), $visibility);
        $this->planSeason($season);

        self::assertSame($expected, $this->shown($season));
        self::assertSame($expected === null ? 0 : 1, $this->seeing($season), 'the organisers are told the same - Birch Street has nobody who could look');
        // Somebody of no team, and of the league's only other team
        self::assertSame([], $this->puzzles($season, PlayerFixture::PLAYER_PRIVATE));
    }

    public function testTheBlockSaysTheNightAndThePuzzleOfTheOwnTeamOnly(): void
    {
        $season = $this->season(['Monday' => ['teams' => ['Amber Owls', 'Birch Street']]], new DateTimeImmutable('2026-10-14 00:30:00'), LeaguePlanVisibility::NightStart);
        $this->planSeason($season);
        $this->plan($season, 'Monday', 1, ['Birch Street' => self::C]);
        $this->play($season, 'Birch Street Two', PlayerFixture::PLAYER_WITH_FAVORITES);

        [$own] = $this->puzzles($season);
        self::assertSame(['Amber Owls', 1, '2026-10-13 19:30', true, self::A], [$own->teamName, $own->weekPosition, $own->localStart->format('Y-m-d H:i'), $own->timeKnown, $own->puzzleId]);
        [$other] = $this->puzzles($season, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame(['Birch Street', self::C], [$other->teamName, $other->puzzleId]);
        self::assertSame(2, $this->seeing($season));
    }

    public function testTheStopwatchStartsANightEarlyButOnlyOnceItRuns(): void
    {
        $season = $this->season(['Monday' => ['teams' => ['Amber Owls']]], new DateTimeImmutable('2026-10-14 18:00:00'), LeaguePlanVisibility::NightStart);
        $this->planSeason($season);
        $start = fn (null|string $first, null|string $startedAt): int => (int) $this->database->executeStatement(
            'UPDATE competition_round SET stopwatch_first_started_at = :first, stopwatch_started_at = :started WHERE id = :round',
            ['first' => $first, 'started' => $startedAt, 'round' => $season->rounds['Monday'][1]],
        );
        self::assertNull($this->shown($season));

        // A start set for later is none yet
        $start('2026-10-14 12:30:00', '2026-10-14 12:30:00');
        self::assertNull($this->shown($season));

        $start(null, '2026-10-14 11:59:00');
        self::assertSame([1, self::A], $this->shown($season));

        // Paused and resumed: the start moved forward, the first one counts
        $start('2026-10-14 11:00:00', '2026-10-14 12:10:00');
        self::assertSame([1, self::A], $this->shown($season));

        // Reset
        $start(null, null);
        self::assertNull($this->shown($season));
    }

    public function testANightWithADayOnlyBeginsWithItsStopwatchOrWhenTheDayIsOverThere(): void
    {
        // Noon of 13 October in Chicago, where it is the 14th now
        $season = $this->season(['Monday' => ['teams' => ['Amber Owls']]], new DateTimeImmutable('2026-10-13 17:00:00'), LeaguePlanVisibility::NightStart);
        $this->planSeason($season);
        $this->database->executeStatement('UPDATE competition_round SET start_time_known = false WHERE id = :round', ['round' => $season->rounds['Monday'][1]]);
        self::assertSame([1, self::A], $this->shown($season));
        self::assertFalse($this->puzzles($season)[0]->timeKnown);

        // Noon of the 14th in Prague, where it is 14:00
        $this->moveFirstNight($season, '2026-10-14 10:00:00', 'Europe/Prague');
        self::assertNull($this->shown($season), 'noon of the day has passed, the day has not');
        // Noon of the 14th in Auckland, where the 15th has begun
        $this->moveFirstNight($season, '2026-10-13 23:00:00', 'Pacific/Auckland');
        self::assertSame([1, self::A], $this->shown($season));

        // Nobody knows where: the day lasts as long as it does anywhere
        $this->database->executeStatement('UPDATE competition SET location_country_code = NULL WHERE id = :event', ['event' => $season->events['Monday']]);
        $this->database->executeStatement('UPDATE competition_series SET location_country_code = NULL WHERE id = (SELECT series_id FROM league WHERE id = :league)', ['league' => $season->leagueId]);
        $this->moveFirstNight($season, '2026-10-13 10:00:00', null);
        self::assertSame([1, self::A], $this->shown($season));
        $this->moveFirstNight($season, '2026-10-14 10:00:00', null);
        self::assertNull($this->shown($season));
        $this->database->executeStatement("UPDATE competition_round SET stopwatch_started_at = '2026-10-14 10:05:00' WHERE id = :round", ['round' => $season->rounds['Monday'][1]]);
        self::assertSame([1, self::A], $this->shown($season));
    }

    public function testANightIsOverForATeamWithItsResult(): void
    {
        $season = $this->season(['Monday' => ['teams' => ['Amber Owls', 'Birch Street']]], new DateTimeImmutable('2026-10-14 11:00:00'), LeaguePlanVisibility::NightStart);
        $this->planSeason($season);
        $season->record('Amber Owls', 1, self::B, RoundEntryResult::finished(3000));
        self::assertNull($this->shown($season));

        $this->visibility($season, LeaguePlanVisibility::BeforeNight);
        self::assertSame([2, self::B], $this->shown($season));
    }

    public function testAMakeUpNightIsTheNightOfATeamThatPlaysItThere(): void
    {
        $season = $this->season(['Monday' => ['teams' => ['Amber Owls', 'Birch Street']]], new DateTimeImmutable('2026-10-14 11:00:00'), LeaguePlanVisibility::NightStart);
        $this->planSeason($season);
        $this->plan($season, 'Monday', 1, ['Birch Street' => self::B]);
        $this->play($season, 'Birch Street One', PlayerFixture::PLAYER_WITH_FAVORITES);
        // Week 1 made up on 1 December, for Amber Owls
        $makeUp = $season->addNight('Monday', 10, [['week' => 1]], ['Amber Owls'], [self::A, self::B, self::C]);
        self::assertNull($this->shown($season), 'its regular night has begun without it');
        self::assertSame([1, self::B], $this->shown($season, PlayerFixture::PLAYER_WITH_FAVORITES));

        $this->database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00' WHERE id = :round", ['round' => $makeUp]);
        self::assertSame([1, self::A], $this->shown($season));
        self::assertSame('06:30', $this->puzzles($season)[0]->localStart->format('H:i'));

        // Before the night: the make-up, not the regular night; and once it is played, the next week
        $this->visibility($season, LeaguePlanVisibility::BeforeNight);
        $this->database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-16 00:00:00' WHERE id = :round", ['round' => $makeUp]);
        self::assertSame('2026-10-15', $this->puzzles($season)[0]->localStart->format('Y-m-d'));
        $season->record('Amber Owls', 10, self::A, RoundEntryResult::finished(3000));
        self::assertSame([2, self::B], $this->shown($season));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function secrets(): iterable
    {
        yield 'the night hides it' => ["UPDATE competition_round_puzzle SET hide_until_round_starts = true, hide_mode = 'entirely', reveal_mode = 'manual' WHERE puzzle_id = :puzzle AND round_id = :first"];
        yield 'a later night hides it' => ["UPDATE competition_round_puzzle SET hide_until_round_starts = true, hide_mode = 'entirely' WHERE puzzle_id = :puzzle AND round_id = :second"];
        yield 'the whole site hides it' => ["UPDATE puzzle SET hide_until = '2026-10-14 12:00:01' WHERE id = :puzzle"];
        yield 'the event is a draft' => ['UPDATE competition SET is_draft = true WHERE id = :event'];
        yield 'the league is not published' => ['UPDATE league SET published_at = NULL WHERE id = :league'];
        yield 'the league\'s home is not public' => ['UPDATE competition_series SET approved_at = NULL WHERE id = (SELECT series_id FROM league WHERE id = :league)'];
        yield 'the team left the league' => ["UPDATE league_entrant SET removed_at = '2026-10-01' WHERE id = :team"];
        yield 'the player only stood in' => ['UPDATE league_entrant_link SET substitute = true WHERE entrant_id = :team'];
        // Anybody may pick an unlinked name from an event's list, a rival's too
        yield 'the player only picked the name' => ["UPDATE competition_participant SET connected_via = 'claim' WHERE player_id = :player"];
        yield 'nobody knows how the player was linked' => ['UPDATE competition_participant SET connected_via = NULL WHERE player_id = :player'];
        yield 'the link was refused' => ["UPDATE league_entrant_link SET kind = 'refused' WHERE entrant_id = :team"];
        yield 'the participant is gone' => ["UPDATE competition_participant SET deleted_at = '2026-10-01' WHERE player_id = :player"];
    }

    #[DataProvider('secrets')]
    public function testWhatStaysSecretWhateverTheSetting(string $change): void
    {
        $season = $this->season(['Monday' => ['teams' => ['Amber Owls']]], new DateTimeImmutable('2026-10-14 11:00:00'), LeaguePlanVisibility::NightStart);
        $this->planSeason($season);
        $values = ['puzzle' => self::A, 'first' => $season->rounds['Monday'][1], 'second' => $season->rounds['Monday'][2], 'event' => $season->events['Monday'], 'league' => $season->leagueId, 'team' => $season->teams['Amber Owls'], 'player' => self::PLAYER];
        self::assertSame([1, self::A], $this->shown($season), 'No canary: it is not shown without the secret.');

        self::assertGreaterThan(0, $this->database->executeStatement($change, array_filter($values, static fn (string $name): bool => str_contains($change, ':' . $name), ARRAY_FILTER_USE_KEY)));

        foreach ([LeaguePlanVisibility::NightStart, LeaguePlanVisibility::BeforeNight] as $visibility) {
            $this->visibility($season, $visibility);
            self::assertNull($this->shown($season), $visibility->value);
            self::assertSame(0, $this->seeing($season), $visibility->value);
        }
    }

    public function testAPictureKeptBackIsLeftOutAndTheNameStays(): void
    {
        $season = $this->season(['Monday' => ['teams' => ['Amber Owls']]], new DateTimeImmutable('2026-10-14 11:00:00'), LeaguePlanVisibility::NightStart);
        $this->planSeason($season);
        $this->database->executeStatement("UPDATE puzzle SET image = 'canary.jpg' WHERE id = :puzzle", ['puzzle' => self::A]);
        self::assertSame(['canary.jpg', false], [$this->puzzles($season)[0]->image, $this->puzzles($season)[0]->imageHidden]);

        $this->database->executeStatement('UPDATE competition_round SET unboxed = true WHERE id = :round', ['round' => $season->rounds['Monday'][1]]);
        self::assertSame([null, true], [$this->puzzles($season)[0]->image, $this->puzzles($season)[0]->imageHidden]);
    }

    public function testAPlayerWithATeamInEachDivisionSeesBoth(): void
    {
        $season = $this->season([
            'Long tables' => ['teams' => ['Amber Owls'], 'division' => 'Competitive', 'day' => 1],
            'Short tables' => ['teams' => ['Driftwood'], 'division' => 'Relaxed'],
        ], new DateTimeImmutable('2026-10-13 11:00:00'), LeaguePlanVisibility::NightStart);
        $this->plan($season, 'Long tables', 1, ['Amber Owls' => self::A]);
        $this->plan($season, 'Short tables', 1, ['Driftwood' => self::C]);
        $this->play($season, 'Driftwood Two', self::PLAYER);

        $shown = array_map(static fn (LeagueTeamPuzzle $puzzle): string => $puzzle->teamName . ' ' . $puzzle->puzzleId, $this->puzzles($season));
        self::assertSame(['Driftwood ' . self::C, 'Amber Owls ' . self::A], $shown, 'the earlier night first');
    }

    /**
     * The organisers are told why a team sees nothing, the first reason that holds.
     */
    public function testEveryTeamWithoutAPuzzleHasItsReason(): void
    {
        $season = $this->season(['Monday' => ['teams' => ['Amber Owls', 'Birch Street', 'Cedar Hill', 'Driftwood', 'Elm Corner', 'Foxglove']]], new DateTimeImmutable('2026-10-14 11:00:00'), LeaguePlanVisibility::NightStart);
        $this->planSeason($season);
        $this->plan($season, 'Monday', 1, ['Cedar Hill' => self::A, 'Driftwood' => self::B, 'Foxglove' => self::A]);

        foreach (['Birch Street', 'Cedar Hill', 'Driftwood', 'Elm Corner'] as $team) {
            $this->play($season, $team . ' One', PlayerFixture::PLAYER_WITH_FAVORITES);
        }

        $this->database->executeStatement("UPDATE competition_participant SET connected_via = 'claim' WHERE name = 'Elm Corner One'");
        $this->database->executeStatement("UPDATE puzzle SET hide_until = '2026-10-14 12:00:01' WHERE id = :puzzle", ['puzzle' => self::B]);
        $view = $this->teamsView($season);
        self::assertSame([2, 6], [$view->seeing, $view->teams], 'Amber Owls and Cedar Hill');
        self::assertSame(['no_player' => 1, 'to_confirm' => 1, 'not_planned' => 1, 'secret' => 1], $view->gaps);

        // Before the first night nobody's has started, planned or not
        $this->database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 12:00:01' WHERE id = :round", ['round' => $season->rounds['Monday'][1]]);
        self::assertSame(['no_player' => 1, 'to_confirm' => 1, 'not_started' => 4], $this->teamsView($season)->gaps);

        foreach ([1, 2, 3] as $week) {
            $season->record('Cedar Hill', $week, self::A, RoundEntryResult::finished(3000));
        }

        self::assertSame(['no_player' => 1, 'to_confirm' => 1, 'not_started' => 3, 'over' => 1], $this->teamsView($season)->gaps);
    }

    /**
     * @param array<string, array{teams: list<string>, division?: string, day?: int}> $evenings
     */
    private function season(array $evenings, DateTimeImmutable $firstNight, LeaguePlanVisibility $visibility): PuzzlePlanSeason
    {
        $season = PuzzlePlanSeason::create($this->entityManager, PlayerFixture::PLAYER_WITH_STRIPE, $firstNight, 3, $evenings, [self::A, self::B, self::C]);
        $this->play($season, 'Amber Owls One', self::PLAYER);
        $this->visibility($season, $visibility);

        return $season;
    }

    private function play(PuzzlePlanSeason $season, string $person, string $playerId): void
    {
        self::assertSame(1, $this->database->executeStatement(
            'UPDATE competition_participant SET player_id = :player, connected_via = \'organiser\' WHERE name = :person AND competition_id IN (SELECT r.competition_id FROM competition_round r INNER JOIN league_week_round x ON x.round_id = r.id INNER JOIN league_week w ON w.id = x.week_id WHERE w.league_id = :league)',
            ['player' => $playerId, 'person' => $person, 'league' => $season->leagueId],
        ));
    }

    private function visibility(PuzzlePlanSeason $season, LeaguePlanVisibility $visibility): void
    {
        $this->database->executeStatement('UPDATE league SET plan_visibility = :visibility WHERE id = :league', ['visibility' => $visibility->value, 'league' => $season->leagueId]);
    }

    private function moveFirstNight(PuzzlePlanSeason $season, string $startsAt, null|string $timezone): void
    {
        $this->database->executeStatement('UPDATE competition_round SET starts_at = :start, timezone = :zone WHERE id = :round', ['start' => $startsAt, 'zone' => $timezone, 'round' => $season->rounds['Monday'][1]]);
    }

    /**
     * Amber Owls: A, B and C on their Mondays.
     */
    private function planSeason(PuzzlePlanSeason $season): void
    {
        foreach ([1 => self::A, 2 => self::B, 3 => self::C] as $week => $puzzleId) {
            $this->plan($season, 'Monday', $week, ['Amber Owls' => $puzzleId]);
        }
    }

    /**
     * @param array<string, string> $puzzles team => puzzle id
     */
    private function plan(PuzzlePlanSeason $season, string $evening, int $night, array $puzzles): void
    {
        foreach ($puzzles as $team => $puzzleId) {
            $this->entityManager->persist(new LeaguePlannedPuzzle(
                Uuid::uuid7(),
                $this->entityManager->find(League::class, $season->leagueId) ?? self::fail('No league.'),
                $this->entityManager->find(LeagueEntrant::class, $season->teams[$team]) ?? self::fail('No team.'),
                $this->entityManager->find(CompetitionRound::class, $season->rounds[$evening][$night]) ?? self::fail('No night.'),
                $this->entityManager->find(Puzzle::class, $puzzleId) ?? self::fail('No puzzle.'),
            ));
        }

        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    /**
     * @return list<LeagueTeamPuzzle>
     */
    private function puzzles(PuzzlePlanSeason $season, string $playerId = self::PLAYER): array
    {
        return self::getContainer()->get(LeagueTeamPuzzles::class)->ofPlayer(self::getContainer()->get(GetLeaguePublicHead::class)->byId($season->leagueId), $playerId);
    }

    /**
     * @return null|array{int, string} week, puzzle
     */
    private function shown(PuzzlePlanSeason $season, string $playerId = self::PLAYER): null|array
    {
        $puzzles = $this->puzzles($season, $playerId);
        self::assertLessThanOrEqual(1, count($puzzles));

        return $puzzles !== [] ? [$puzzles[0]->weekPosition, $puzzles[0]->puzzleId] : null;
    }

    private function seeing(PuzzlePlanSeason $season): int
    {
        return $this->teamsView($season)->seeing;
    }

    private function teamsView(PuzzlePlanSeason $season): LeaguePlanTeamsView
    {
        return self::getContainer()->get(LeaguePuzzlePlanReader::class)->read($season->leagueId, PlayerFixture::PLAYER_WITH_STRIPE)->teamsView;
    }
}
