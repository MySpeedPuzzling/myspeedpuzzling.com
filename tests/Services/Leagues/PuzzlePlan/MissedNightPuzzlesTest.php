<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues\PuzzlePlan;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueEntrant;
use SpeedPuzzling\Web\Entity\LeagueEntryLink;
use SpeedPuzzling\Web\Entity\LeaguePlannedPuzzle;
use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\PlannedRoundPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\RoundEntryResult;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Which puzzle a make-up night starts from, team by team (docs/features/leagues/puzzle-plan.md "On the night") - read as
 * the entry pages read it, PlannedRoundPuzzles.
 */
final class MissedNightPuzzlesTest extends KernelTestCase
{
    private const string A = PuzzleFixture::PUZZLE_500_01;
    private const string B = PuzzleFixture::PUZZLE_500_02;
    private const string C = PuzzleFixture::PUZZLE_500_03;

    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testEachTeamStartsFromThePuzzleItMissed(): void
    {
        $season = $this->season(['Monday' => ['teams' => ['Amber Owls', 'Birch Street', 'Cedar Foxes', 'Dune Hares', 'Elm Otters']]]);
        $this->plan($season, 'Monday', 1, ['Amber Owls' => self::A, 'Birch Street' => self::B, 'Cedar Foxes' => self::A, 'Dune Hares' => self::C]);
        // Another week's plan never comes into it
        $this->plan($season, 'Monday', 2, ['Amber Owls' => self::B, 'Cedar Foxes' => self::B, 'Elm Otters' => self::B]);
        $season->record('Birch Street', 1, null, RoundEntryResult::didNotStart());
        $season->record('Cedar Foxes', 1, self::B, RoundEntryResult::finished(3000));
        // The night holds A and B only
        $makeUp = $season->addNight('Monday', 10, [['week' => 1]], ['Amber Owls', 'Birch Street', 'Cedar Foxes', 'Dune Hares', 'Elm Otters'], [self::B, self::A]);

        self::assertSame([
            'Amber Owls' => self::A, // no result
            'Birch Street' => self::B, // did not start
            // Cedar Foxes played, the puzzle of Dune Hares is not here, Elm Otters had nothing planned that week
        ], $this->starts($season, $makeUp));

        // A result of the night itself changes nothing of where it starts; one on another make-up of the week does
        $season->record('Amber Owls', 10, self::B, RoundEntryResult::finished(3000));
        $season->addNight('Monday', 11, [['week' => 1]], ['Birch Street'], [self::A, self::B]);
        $season->record('Birch Street', 11, self::A, RoundEntryResult::finished(3000));
        self::assertSame(['Amber Owls' => self::A], $this->starts($season, $makeUp));
    }

    public function testEachDivisionHasItsOwnWeekOnOneNight(): void
    {
        $season = $this->season([
            'Monday' => ['teams' => ['Amber Owls', 'Birch Street'], 'division' => 'Open'],
            'Tuesday' => ['teams' => ['Cedar Foxes', 'Dune Hares'], 'division' => 'Relaxed', 'day' => 1],
        ], weeks: 3);

        foreach ([1 => self::A, 2 => self::B, 3 => self::C] as $week => $puzzleId) {
            $this->plan($season, 'Monday', $week, ['Amber Owls' => $puzzleId, 'Birch Street' => $puzzleId]);
            $this->plan($season, 'Tuesday', $week, ['Cedar Foxes' => $puzzleId, 'Dune Hares' => $puzzleId]);
        }

        $season->record('Dune Hares', 2, self::B, RoundEntryResult::finished(3000));
        $both = $season->addNight('Monday', 10, [['week' => 1, 'division' => 'Open'], ['week' => 2, 'division' => 'Relaxed']], ['Amber Owls', 'Cedar Foxes', 'Dune Hares'], [self::A, self::B, self::C]);
        self::assertSame(['Amber Owls' => self::A, 'Cedar Foxes' => self::B], $this->starts($season, $both));

        // In one room with the other division's regular night: a make-up for the one, a night like any other for the other
        $shared = $season->addNight('Monday', 11, [['week' => 3, 'division' => 'Open', 'regular' => true], ['week' => 3, 'division' => 'Relaxed']], ['Birch Street', 'Cedar Foxes'], [self::A, self::B, self::C]);
        self::assertSame(['Cedar Foxes' => self::C], $this->starts($season, $shared));
        $this->plan($season, 'Monday', 11, ['Birch Street' => self::B]);
        self::assertSame(['Birch Street' => self::B, 'Cedar Foxes' => self::C], $this->starts($season, $shared));
    }

    public function testTheWeekSetByHandDecidesAndTwoPuzzlesAreNoAnswer(): void
    {
        $season = $this->season(['Monday' => ['teams' => ['Amber Owls', 'Birch Street', 'Cedar Foxes']]], weeks: 3);
        $this->plan($season, 'Monday', 1, ['Amber Owls' => self::A, 'Birch Street' => self::A]);
        $this->plan($season, 'Monday', 2, ['Amber Owls' => self::B, 'Birch Street' => self::B, 'Cedar Foxes' => self::B]);
        $makeUp = $season->addNight('Monday', 10, [['week' => 2]], ['Amber Owls', 'Birch Street', 'Cedar Foxes'], [self::A, self::B]);
        $this->countsForWeek($season, 'Amber Owls', 10, 1);
        self::assertSame(['Amber Owls' => self::A, 'Birch Street' => self::B, 'Cedar Foxes' => self::B], $this->starts($season, $makeUp));

        // Entered in two regular nights of the week with different puzzles - even when only one of them is on the make-up;
        // and a plan left on the make-up itself is no plan
        $season->addNight('Monday', 11, [['week' => 2, 'regular' => true]], ['Birch Street'], [self::A, self::B, self::C]);
        $this->plan($season, 'Monday', 11, ['Birch Street' => self::C]);
        $this->plan($season, 'Monday', 10, ['Birch Street' => self::A, 'Cedar Foxes' => self::A]);
        self::assertSame(['Amber Owls' => self::A, 'Cedar Foxes' => self::B], $this->starts($season, $makeUp));
    }

    /**
     * @param array<string, array{teams: list<string>, day?: int, division?: string}> $evenings
     */
    private function season(array $evenings, int $weeks = 2): PuzzlePlanSeason
    {
        return PuzzlePlanSeason::create($this->entityManager, PlayerFixture::PLAYER_WITH_STRIPE, new DateTimeImmutable('2026-10-14 00:00:00'), $weeks, $evenings, [self::A, self::B, self::C]);
    }

    /**
     * Rows as the organiser's plan leaves them, also where the page would not offer a place any more.
     *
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

    private function countsForWeek(PuzzlePlanSeason $season, string $team, int $night, int $week): void
    {
        $this->entityManager->persist(new LeagueEntryLink(
            Uuid::uuid7(),
            $this->entityManager->find(League::class, $season->leagueId) ?? self::fail('No league.'),
            null,
            $this->entityManager->find(CompetitionTeam::class, $season->entries[$team][$night]) ?? self::fail('No entry.'),
            $this->entityManager->find(LeagueEntrant::class, $season->teams[$team]) ?? self::fail('No team.'),
            new DateTimeImmutable('2026-12-01 00:00:00'),
            week: $this->entityManager->find(LeagueWeek::class, $season->weeks[$week]) ?? self::fail('No week.'),
        ));
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    /**
     * @return array<string, string> team => the puzzle the night starts it from, in the teams' order
     */
    private function starts(PuzzlePlanSeason $season, string $night): array
    {
        $planned = self::getContainer()->get(PlannedRoundPuzzles::class)->ofRounds([$night])[$night] ?? [];
        /** @var array<string, string> $puzzleOf */
        $puzzleOf = $this->entityManager->getConnection()->fetchAllKeyValue('SELECT id, puzzle_id FROM competition_round_puzzle WHERE round_id = :round', ['round' => $night]);
        $starts = [];

        foreach ($season->entries as $team => $entries) {
            foreach ($entries as $entryId) {
                if (isset($planned['team:' . $entryId])) {
                    $starts[$team] = $puzzleOf[$planned['team:' . $entryId]];
                }
            }
        }

        self::assertCount(count($planned), $starts);

        return $starts;
    }
}
