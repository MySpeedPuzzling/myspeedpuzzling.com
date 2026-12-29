<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler\Leagues;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueDivisionsInUse;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueRoundRefused;
use SpeedPuzzling\Web\Exceptions\LeagueWeeksChanged;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Message\AddRoundsToLeague;
use SpeedPuzzling\Web\Message\SetLeagueDivisions;
use SpeedPuzzling\Web\Message\SetLeagueGroups;
use SpeedPuzzling\Web\Message\SetLeagueWeeks;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\League\LeagueNamedItem;
use SpeedPuzzling\Web\Value\League\LeagueRoundToAdd;
use SpeedPuzzling\Web\Value\League\LeagueWeekRoundSetting;
use SpeedPuzzling\Web\Value\League\LeagueWeekSetting;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * SetLeagueDivisions, SetLeagueGroups, SetLeagueWeeks, AddRoundsToLeague (docs/features/leagues/README.md "Write model").
 */
final class LeagueStructureHandlersTest extends LeagueHandlerTestCase
{
    public function testDivisionsAreRenamedReorderedAndAddedAsAWholeList(): void
    {
        $this->messageBus->dispatch(new SetLeagueDivisions(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueNamedItem(LeagueFixture::LEAGUE_DIVISION_RELAXED, 'Casual'),
            new LeagueNamedItem(LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, ' Competitive '),
            new LeagueNamedItem(null, 'Juniors'),
        ], actingPlayerId: null));

        self::assertSame(
            [['name' => 'Casual', 'position' => 1], ['name' => 'Competitive', 'position' => 2], ['name' => 'Juniors', 'position' => 3]],
            $this->connection->fetchAllAssociative('SELECT name, position FROM league_division WHERE league_id = :id ORDER BY position', ['id' => LeagueFixture::LEAGUE_PAIRS]),
        );
        self::assertSame(LeagueFixture::LEAGUE_DIVISION_RELAXED, $this->connection->fetchOne('SELECT id FROM league_division WHERE name = :name', ['name' => 'Casual']), 'the id stays');
    }

    public function testDivisionNamesAreUniqueCaseIgnoredAndLimited(): void
    {
        foreach (
            [
            LeagueInputRefused::DUPLICATE => [new LeagueNamedItem(null, 'Open'), new LeagueNamedItem(null, 'OPEN')],
            LeagueInputRefused::EMPTY => [new LeagueNamedItem(null, ' ')],
            LeagueInputRefused::TOO_LONG => [new LeagueNamedItem(null, str_repeat('x', 61))],
            LeagueInputRefused::UNKNOWN => [new LeagueNamedItem(LeagueFixture::LEAGUE_GROUP_NORTH, 'Not a division')],
            LeagueInputRefused::TOO_MANY => array_map(static fn (int $i): LeagueNamedItem => new LeagueNamedItem(null, 'Division ' . $i), range(1, 13)),
            ] as $reason => $divisions
        ) {
            try {
                $this->messageBus->dispatch(new SetLeagueDivisions(LeagueFixture::LEAGUE_RIVERBEND, $divisions, actingPlayerId: null));
                self::fail('LeagueInputRefused expected: ' . $reason);
            } catch (LeagueInputRefused $exception) {
                self::assertSame($reason, $exception->reason);
            }
        }

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM league_division WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_RIVERBEND]));
    }

    public function testRemovingADivisionInUseNeedsAConfirmation(): void
    {
        $keepCompetitive = [new LeagueNamedItem(LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, 'Competitive')];
        // Points by the place in the whole round are a choice between divisions: gone with the last but one
        $this->connection->executeStatement(
            "UPDATE league SET rules = rules || '{\"scoring\": {\"key\": \"points_table\", \"params\": {\"table\": [3, 1]}}, \"pointsFrom\": \"whole_round\"}' WHERE id = :id",
            ['id' => LeagueFixture::LEAGUE_PAIRS],
        );

        try {
            $this->messageBus->dispatch(new SetLeagueDivisions(LeagueFixture::LEAGUE_PAIRS, $keepCompetitive, actingPlayerId: null));
            self::fail('LeagueDivisionsInUse expected');
        } catch (LeagueDivisionsInUse $exception) {
            self::assertSame(LeagueDivisionsInUse::IN_USE, $exception->reason);
            self::assertSame(['Relaxed'], $exception->divisionNames);
            self::assertSame(3, $exception->entrantCount);
            self::assertSame(10, $exception->weekRoundCount);
        }

        $this->clear();
        $this->messageBus->dispatch(new SetLeagueDivisions(LeagueFixture::LEAGUE_PAIRS, $keepCompetitive, actingPlayerId: null, confirmClearing: true));

        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM league_division WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));
        self::assertSame(3, $this->rows('SELECT COUNT(*) FROM league_entrant WHERE league_id = :id AND division_id IS NULL', ['id' => LeagueFixture::LEAGUE_PAIRS]));
        self::assertSame(11, $this->rows('SELECT COUNT(*) FROM league_week_round'));
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM league WHERE id = :id AND rules ->> 'pointsFrom' IS NOT NULL", ['id' => LeagueFixture::LEAGUE_PAIRS]));
    }

    public function testTheFirstDivisionOfALeagueWithRoundsNeedsAConfirmation(): void
    {
        $unlinked = $this->messageBus->dispatch(new SetLeagueDivisions(LeagueFixture::LEAGUE_PAIRS, [], actingPlayerId: null, confirmClearing: true))->last(HandledStamp::class)?->getResult();
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM league_division WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));
        // Sam plays for Tea & Tiles and stands in for Sky Pieces; both now share "no division" - his own team keeps him
        self::assertSame([LeagueFixture::PARTICIPANT_A_SUB_SAM], $unlinked);
        self::assertSame(
            [LeagueFixture::ENTRANT_TEA_AND_TILES],
            $this->connection->fetchFirstColumn("SELECT entrant_id FROM league_entrant_link WHERE participant_id = :id AND kind = 'linked'", ['id' => LeagueFixture::PARTICIPANT_A_SUB_SAM]),
        );
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM league_week_round'));

        $this->clear();
        $this->messageBus->dispatch(new SetLeagueWeeks(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueWeekSetting(LeagueFixture::week(1), rounds: [new LeagueWeekRoundSetting(LeagueFixture::round('a', 'competitive', 1))]),
        ], $this->weeksVersion(LeagueFixture::LEAGUE_PAIRS), null));

        try {
            $this->messageBus->dispatch(new SetLeagueDivisions(LeagueFixture::LEAGUE_PAIRS, [new LeagueNamedItem(null, 'Open')], actingPlayerId: null));
            self::fail('LeagueDivisionsInUse expected');
        } catch (LeagueDivisionsInUse $exception) {
            self::assertSame(LeagueDivisionsInUse::UNMAPPED_ROUNDS, $exception->reason);
            self::assertSame(1, $exception->weekRoundCount);
        }
    }

    public function testGroupsGoingAwayLeaveTheirTeamsWithoutASide(): void
    {
        $this->messageBus->dispatch(new SetLeagueGroups(LeagueFixture::LEAGUE_PAIRS, [new LeagueNamedItem(LeagueFixture::LEAGUE_GROUP_SOUTH, 'South side')]));

        self::assertSame(['South side'], $this->connection->fetchFirstColumn('SELECT name FROM league_group WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));
        // North's four (one removed) + Relaxed's three, which have no side
        self::assertSame(7, $this->rows('SELECT COUNT(*) FROM league_entrant WHERE league_id = :id AND group_id IS NULL', ['id' => LeagueFixture::LEAGUE_PAIRS]));
    }

    public function testWeeksNeedTheVersionTheyWereReadAt(): void
    {
        try {
            $this->messageBus->dispatch(new SetLeagueWeeks(LeagueFixture::LEAGUE_PAIRS, [], 'stale', null));
            self::fail('LeagueWeeksChanged expected');
        } catch (LeagueWeeksChanged $exception) {
            self::assertSame($this->weeksVersion(LeagueFixture::LEAGUE_PAIRS), $exception->currentVersion);
        }

        self::assertSame(5, $this->rows('SELECT COUNT(*) FROM league_week WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));
    }

    public function testWeeksAreReplacedKeepingTheirIds(): void
    {
        $version = $this->weeksVersion(LeagueFixture::LEAGUE_PAIRS);
        $this->messageBus->dispatch(new SetLeagueWeeks(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueWeekSetting(LeagueFixture::week(2), 'Opening night', new DateTimeImmutable('2027-01-18'), rounds: [
                new LeagueWeekRoundSetting(LeagueFixture::round('a', 'competitive', 2), LeagueFixture::LEAGUE_DIVISION_COMPETITIVE),
                new LeagueWeekRoundSetting(LeagueFixture::round('b', 'relaxed', 2), LeagueFixture::LEAGUE_DIVISION_RELAXED),
            ]),
            new LeagueWeekSetting(null, null, null, counts: false),
        ], $version, PlayerFixture::PLAYER_WITH_STRIPE));

        self::assertSame([
            ['id' => LeagueFixture::week(2), 'position' => 1, 'name' => 'Opening night', 'starts_on' => '2027-01-18', 'counts' => true],
        ], $this->connection->fetchAllAssociative('SELECT id, position, name, starts_on, counts FROM league_week WHERE league_id = :id AND counts ORDER BY position', ['id' => LeagueFixture::LEAGUE_PAIRS]));
        self::assertSame(2, $this->rows('SELECT COUNT(*) FROM league_week WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));
        self::assertSame(2, $this->rows('SELECT COUNT(*) FROM league_week_round'));
        self::assertNotSame($version, $this->weeksVersion(LeagueFixture::LEAGUE_PAIRS));
    }

    public function testARoundNewToTheLeagueIsChecked(): void
    {
        // Riverbend's league is solo and lives under the organization
        $cases = [
            LeagueRoundRefused::CATEGORY => [LeagueFixture::LEAGUE_RIVERBEND, new LeagueWeekRoundSetting(LeagueFixture::round('a', 'competitive', 1))],
            LeagueRoundRefused::UNKNOWN => [LeagueFixture::LEAGUE_PAIRS, new LeagueWeekRoundSetting('018d0060-0000-0000-0000-00000000ffff', LeagueFixture::LEAGUE_DIVISION_COMPETITIVE)],
        ];

        foreach ($cases as $reason => [$leagueId, $setting]) {
            try {
                $this->messageBus->dispatch(new AddRoundsToLeague($leagueId, [new LeagueRoundToAdd($setting)], null));
                self::fail('LeagueRoundRefused expected: ' . $reason);
            } catch (LeagueRoundRefused $exception) {
                self::assertSame($reason, $exception->reason);
            }
        }
    }

    public function testARoundOutsideTheHomeIsTakenAndASharedRoundMapsToEachDivision(): void
    {
        // Another organiser's pairs round (J16) - taken; the organiser page labels it
        $this->messageBus->dispatch(new AddRoundsToLeague(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueRoundToAdd(new LeagueWeekRoundSetting(OfficialResultsFixture::ROUND_PAIRS, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE), LeagueFixture::week(1)),
            // A round of the league for the other division too (both divisions in one room)
            new LeagueRoundToAdd(new LeagueWeekRoundSetting(LeagueFixture::round('a', 'competitive', 1), LeagueFixture::LEAGUE_DIVISION_RELAXED), LeagueFixture::week(1)),
        ], null));

        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM league_week_round WHERE round_id = :round', ['round' => OfficialResultsFixture::ROUND_PAIRS]));
        self::assertSame(2, $this->rows('SELECT COUNT(*) FROM league_week_round WHERE round_id = :round', ['round' => LeagueFixture::round('a', 'competitive', 1)]));
    }

    public function testAMakeUpIsProposedByItsPuzzleFirst(): void
    {
        // The make-up night of week 3 played week 2's puzzle: without a week named it joins week 2 as a make-up
        $version = $this->weeksVersion(LeagueFixture::LEAGUE_PAIRS);
        $weeks = [];

        for ($week = 1; $week <= 5; $week++) {
            $weeks[] = new LeagueWeekSetting(LeagueFixture::week($week), null, $this->startsOn($week), rounds: [
                new LeagueWeekRoundSetting(LeagueFixture::round('a', 'competitive', $week), LeagueFixture::LEAGUE_DIVISION_COMPETITIVE),
                new LeagueWeekRoundSetting(LeagueFixture::round('b', 'competitive', $week), LeagueFixture::LEAGUE_DIVISION_COMPETITIVE),
            ]);
        }

        $this->messageBus->dispatch(new SetLeagueWeeks(LeagueFixture::LEAGUE_PAIRS, $weeks, $version, null));
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $round = $entityManager->find(CompetitionRound::class, LeagueFixture::ROUND_A_MAKE_UP_3);
        $puzzle = $entityManager->find(Puzzle::class, PuzzleFixture::PUZZLE_6000);
        self::assertNotNull($round);
        self::assertNotNull($puzzle);
        $entityManager->persist(new CompetitionRoundPuzzle(Uuid::uuid7(), $round, $puzzle));
        $entityManager->flush();
        $this->clear();

        $this->messageBus->dispatch(new AddRoundsToLeague(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueRoundToAdd(new LeagueWeekRoundSetting(LeagueFixture::ROUND_A_MAKE_UP_3, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE)),
        ], null));

        self::assertSame(
            ['week_id' => LeagueFixture::week(2), 'make_up' => true],
            $this->connection->fetchAssociative('SELECT week_id, make_up FROM league_week_round WHERE round_id = :round', ['round' => LeagueFixture::ROUND_A_MAKE_UP_3]),
        );

        // For Relaxed (no regular puzzles anywhere) the date decides: week 3, a regular round
        $this->clear();
        $this->messageBus->dispatch(new AddRoundsToLeague(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueRoundToAdd(new LeagueWeekRoundSetting(LeagueFixture::ROUND_A_MAKE_UP_3, LeagueFixture::LEAGUE_DIVISION_RELAXED)),
        ], null));

        self::assertSame(
            ['week_id' => LeagueFixture::week(3), 'make_up' => false],
            $this->connection->fetchAssociative('SELECT week_id, make_up FROM league_week_round WHERE round_id = :round AND league_division_id = :division', ['round' => LeagueFixture::ROUND_A_MAKE_UP_3, 'division' => LeagueFixture::LEAGUE_DIVISION_RELAXED]),
        );
    }

    public function testASeasonOfTheSamePuzzlesIsAddedByItsDates(): void
    {
        $pool = [PuzzleFixture::PUZZLE_5000, PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_1000_05];

        // Into weeks that are there and empty
        $this->emptySeason([1, 2, 3, 4, 5]);
        $nights = array_map(fn (int $week): string => $this->night($week, 0, $pool), [1, 2, 3, 4, 5]);
        self::assertSame([], $this->add($nights));
        self::assertSame(array_map(LeagueFixture::week(...), [1, 2, 3, 4, 5]), array_map($this->weekOf(...), $nights));

        // Into no weeks at all: a week for each
        $this->emptySeason([]);
        $nights = array_map(fn (int $week): string => $this->night($week, 0, $pool), [1, 2, 3, 4, 5, 6]);
        self::assertSame([], $this->add($nights));
        self::assertCount(6, array_unique(array_map($this->weekOf(...), $nights)));

        // Two nights a week: both into it
        $this->emptySeason([]);
        $nights = [];

        foreach ([1, 2, 3, 4, 5, 6] as $week) {
            array_push($nights, $this->night($week, 0, $pool), $this->night($week, 1, $pool));
        }

        self::assertSame([], $this->add($nights));
        $weekIds = array_map($this->weekOf(...), $nights);
        self::assertCount(6, array_unique($weekIds));

        foreach (array_chunk($weekIds, 2) as [$first, $second]) {
            self::assertSame($first, $second);
        }
    }

    public function testAMakeUpIsFoundWhenItIsAddedTogetherWithItsSeason(): void
    {
        $this->emptySeason([]);
        $puzzles = [PuzzleFixture::PUZZLE_5000, PuzzleFixture::PUZZLE_6000, PuzzleFixture::PUZZLE_1000_05, PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1000_02];
        $nights = array_map(fn (int $week): string => $this->night($week, 0, [$puzzles[$week - 1]]), [1, 2, 3, 4, 5]);
        $makeUp = $this->night(4, 2, [$puzzles[1]]);

        $made = $this->add([...$nights, $makeUp]);
        self::assertSame([['roundId' => $makeUp, 'weekId' => $this->weekOf($nights[1])]], $made);
        self::assertSame($this->weekOf($nights[1]), $this->weekOf($makeUp));
        self::assertCount(5, array_unique(array_map($this->weekOf(...), $nights)));
    }

    /**
     * A night placed in the same message - in a week chosen by hand or a new week of its own - counts as a regular night
     * for a later automatic night's make-up check, as one already in the league does.
     */
    public function testANightPinnedInTheSameAddIsARegularNightForTheMakeUpCheck(): void
    {
        $this->emptySeason([1, 2, 3, 4, 5]);
        $puzzle = [PuzzleFixture::PUZZLE_5000];
        $pinned = $this->night(1, 0, $puzzle);
        $later = $this->night(2, 0, $puzzle);

        $envelope = $this->messageBus->dispatch(new AddRoundsToLeague(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueRoundToAdd(new LeagueWeekRoundSetting($pinned, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE), LeagueFixture::week(1)),
            new LeagueRoundToAdd(new LeagueWeekRoundSetting($later, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE)),
        ], null));
        $this->clear();

        self::assertSame([['roundId' => $later, 'weekId' => LeagueFixture::week(1)]], $envelope->last(HandledStamp::class)?->getResult());
        self::assertSame(LeagueFixture::week(1), $this->weekOf($later));

        // The same with a new week of its own
        $this->emptySeason([]);
        $pinned = $this->night(1, 0, $puzzle);
        $later = $this->night(2, 0, $puzzle);

        $envelope = $this->messageBus->dispatch(new AddRoundsToLeague(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueRoundToAdd(new LeagueWeekRoundSetting($pinned, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE), newWeek: true),
            new LeagueRoundToAdd(new LeagueWeekRoundSetting($later, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE)),
        ], null));
        $this->clear();

        self::assertSame([['roundId' => $later, 'weekId' => $this->weekOf($pinned)]], $envelope->last(HandledStamp::class)?->getResult());
        self::assertSame($this->weekOf($pinned), $this->weekOf($later));
    }

    public function testAnotherNightOfAnEarlierWeeksPuzzlesAddedAloneIsItsMakeUpUntilTheyAreARotation(): void
    {
        $pool = [PuzzleFixture::PUZZLE_5000, PuzzleFixture::PUZZLE_6000];
        $this->emptySeason([1, 2, 3, 4, 5]);
        $this->add([$this->night(1, 0, $pool)]);

        $second = $this->night(2, 0, $pool);
        self::assertSame([['roundId' => $second, 'weekId' => LeagueFixture::week(1)]], $this->add([$second]));

        // Each by its date, the third week with them is the season's way to play
        $third = $this->night(3, 0, $pool);
        self::assertSame([], $this->add([$third]));
        self::assertSame(LeagueFixture::week(3), $this->weekOf($third));

        // A week that plays something else: its night with the pool makes up for something
        $this->add([$this->night(4, 0, [PuzzleFixture::PUZZLE_1000_01])]);
        $this->connection->executeStatement('UPDATE league_week_round SET make_up = false, week_id = :two WHERE round_id = :second', ['two' => LeagueFixture::week(2), 'second' => $second]);
        $this->clear();
        $extra = $this->night(4, 1, $pool);
        self::assertSame([], $this->add([$extra]), 'of three weeks with these puzzles none is the one - the organiser says which');
        self::assertSame(LeagueFixture::week(4), $this->weekOf($extra));
    }

    public function testANightWithOtherPuzzlesInOneWeekDoesNotEndTheRotation(): void
    {
        $pool = [PuzzleFixture::PUZZLE_5000, PuzzleFixture::PUZZLE_6000];
        $this->emptySeason([1, 2, 3, 4, 5]);
        $nights = array_map(fn (int $week): string => $this->night($week, 0, $pool), [1, 2, 3, 4]);
        // The make-up night of all divisions has another division's puzzles
        $shared = $this->night(2, 3, [PuzzleFixture::PUZZLE_1000_01]);

        self::assertSame([], $this->add([...$nights, $shared]));
        self::assertSame(LeagueFixture::week(2), $this->weekOf($nights[1]));
    }

    public function testTheDivisionOfAWeekRoundFollowsTheLeague(): void
    {
        $round = LeagueFixture::round('a', 'competitive', 1);
        $version = $this->weeksVersion(LeagueFixture::LEAGUE_PAIRS);

        foreach (
            [
            LeagueInputRefused::DIVISION_REQUIRED => null,
            LeagueInputRefused::UNKNOWN => LeagueFixture::LEAGUE_GROUP_NORTH,
            ] as $reason => $divisionId
        ) {
            try {
                $this->messageBus->dispatch(new SetLeagueWeeks(LeagueFixture::LEAGUE_PAIRS, [new LeagueWeekSetting(null, rounds: [new LeagueWeekRoundSetting($round, $divisionId)])], $version, null));
                self::fail('LeagueInputRefused expected: ' . $reason);
            } catch (LeagueInputRefused $exception) {
                self::assertSame($reason, $exception->reason);
            }
        }

        try {
            $this->messageBus->dispatch(new SetLeagueWeeks(LeagueFixture::LEAGUE_PAIRS, [new LeagueWeekSetting(null, rounds: [
                new LeagueWeekRoundSetting($round, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE),
                new LeagueWeekRoundSetting($round, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE),
            ])], $version, null));
            self::fail('LeagueRoundRefused expected');
        } catch (LeagueRoundRefused $exception) {
            self::assertSame(LeagueRoundRefused::DUPLICATE, $exception->reason);
        }

        self::assertSame(21, $this->rows('SELECT COUNT(*) FROM league_week_round'), 'a refused message changes nothing');
    }

    public function testOnlyTheEventsTeamAddsItsRoundAndARoundAlreadyInTheLeagueIsNotCheckedAgain(): void
    {
        // Week 5 keeps only its Relaxed rounds; Competitive A of week 5 is no longer in the league
        $version = $this->weeksVersion(LeagueFixture::LEAGUE_PAIRS);
        $weeks = [];

        for ($week = 1; $week <= 5; $week++) {
            $rounds = [
                new LeagueWeekRoundSetting(LeagueFixture::round('a', 'relaxed', $week), LeagueFixture::LEAGUE_DIVISION_RELAXED),
                new LeagueWeekRoundSetting(LeagueFixture::round('b', 'relaxed', $week), LeagueFixture::LEAGUE_DIVISION_RELAXED),
            ];

            if ($week < 5) {
                $rounds[] = new LeagueWeekRoundSetting(LeagueFixture::round('a', 'competitive', $week), LeagueFixture::LEAGUE_DIVISION_COMPETITIVE);
            }

            $weeks[] = new LeagueWeekSetting(LeagueFixture::week($week), null, $this->startsOn($week), rounds: $rounds);
        }

        // A player who cannot edit the venues takes no round out, as they could not put it back - and may re-save those the
        // league holds
        try {
            $this->messageBus->dispatch(new SetLeagueWeeks(LeagueFixture::LEAGUE_PAIRS, $weeks, $version, PlayerFixture::PLAYER_REGULAR));
            self::fail('LeagueInputRefused expected');
        } catch (LeagueInputRefused $refused) {
            self::assertSame(LeagueInputRefused::NIGHTS_NOT_YOURS, $refused->reason);
        }

        $this->clear();
        $this->messageBus->dispatch(new SetLeagueWeeks(LeagueFixture::LEAGUE_PAIRS, $weeks, $version, PlayerFixture::PLAYER_WITH_STRIPE));
        $this->clear();
        $this->messageBus->dispatch(new SetLeagueWeeks(LeagueFixture::LEAGUE_PAIRS, $weeks, $this->weeksVersion(LeagueFixture::LEAGUE_PAIRS), PlayerFixture::PLAYER_REGULAR));
        self::assertSame(14, $this->rows('SELECT COUNT(*) FROM league_week_round'));

        $add = new AddRoundsToLeague(LeagueFixture::LEAGUE_PAIRS, [new LeagueRoundToAdd(new LeagueWeekRoundSetting(LeagueFixture::round('a', 'competitive', 5), LeagueFixture::LEAGUE_DIVISION_COMPETITIVE))], PlayerFixture::PLAYER_REGULAR);

        try {
            $this->messageBus->dispatch($add);
            self::fail('LeagueAccessDenied expected');
        } catch (LeagueAccessDenied) {
        }

        $this->clear();
        $this->messageBus->dispatch(new AddRoundsToLeague($add->leagueId, $add->rounds, PlayerFixture::PLAYER_WITH_STRIPE));

        // Into week 5 by its date
        self::assertSame(LeagueFixture::week(5), $this->connection->fetchOne('SELECT week_id FROM league_week_round WHERE round_id = :round', ['round' => LeagueFixture::round('a', 'competitive', 5)]));
        self::assertSame(5, $this->rows('SELECT COUNT(*) FROM league_week WHERE league_id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]));

        $this->clear();

        try {
            $this->messageBus->dispatch(new AddRoundsToLeague($add->leagueId, $add->rounds, null));
            self::fail('LeagueRoundRefused expected');
        } catch (LeagueRoundRefused $exception) {
            self::assertSame(LeagueRoundRefused::DUPLICATE, $exception->reason);
        }
    }

    public function testARoundWithoutAWeekStartsANewOnePlacedByDate(): void
    {
        // Week 3 goes (with its rounds) - its rounds come back into a new week dated by them
        $version = $this->weeksVersion(LeagueFixture::LEAGUE_PAIRS);
        $weeks = [];

        foreach ([1, 2, 4, 5] as $week) {
            $weeks[] = new LeagueWeekSetting(LeagueFixture::week($week), null, $this->startsOn($week), rounds: [
                new LeagueWeekRoundSetting(LeagueFixture::round('a', 'competitive', $week), LeagueFixture::LEAGUE_DIVISION_COMPETITIVE),
            ]);
        }

        $this->messageBus->dispatch(new SetLeagueWeeks(LeagueFixture::LEAGUE_PAIRS, $weeks, $version, null));
        $this->clear();

        $this->messageBus->dispatch(new AddRoundsToLeague(LeagueFixture::LEAGUE_PAIRS, [
            new LeagueRoundToAdd(new LeagueWeekRoundSetting(LeagueFixture::round('a', 'competitive', 3), LeagueFixture::LEAGUE_DIVISION_COMPETITIVE)),
            // Venue B plays the next day - the same new week
            new LeagueRoundToAdd(new LeagueWeekRoundSetting(LeagueFixture::round('b', 'competitive', 3), LeagueFixture::LEAGUE_DIVISION_COMPETITIVE)),
            new LeagueRoundToAdd(new LeagueWeekRoundSetting(LeagueFixture::ROUND_A_MAKE_UP_3, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, makeUp: true), LeagueFixture::week(4)),
        ], null));

        $rows = $this->connection->fetchAllAssociative(
            'SELECT w.id, w.position, COUNT(wr.id) AS rounds FROM league_week w LEFT JOIN league_week_round wr ON wr.week_id = w.id WHERE w.league_id = :id GROUP BY w.id, w.position ORDER BY w.position',
            ['id' => LeagueFixture::LEAGUE_PAIRS],
        );

        self::assertCount(5, $rows);
        self::assertSame([LeagueFixture::week(1), LeagueFixture::week(2)], [$rows[0]['id'], $rows[1]['id']]);
        self::assertNotContains($rows[2]['id'], array_map(LeagueFixture::week(...), [1, 2, 3, 4, 5]), 'a new week, third by its date');
        self::assertSame(2, $rows[2]['rounds']);
        self::assertSame([LeagueFixture::week(4), 2], [$rows[3]['id'], $rows[3]['rounds']], 'the make-up into the week named');
        self::assertSame([1, 2, 3, 4, 5], array_column($rows, 'position'));
    }

    /**
     * The league with these weeks of its own only, all empty
     *
     * @param list<int> $weeks
     */
    private function emptySeason(array $weeks): void
    {
        $this->connection->executeStatement('DELETE FROM league_week_round WHERE week_id IN (SELECT id FROM league_week WHERE league_id = :id)', ['id' => LeagueFixture::LEAGUE_PAIRS]);

        foreach (array_diff([1, 2, 3, 4, 5], $weeks) as $week) {
            $this->connection->delete('league_week', ['id' => LeagueFixture::week($week)]);
        }

        $this->clear();
    }

    /**
     * A new night of venue A, `$day` days into a week of the season
     *
     * @param list<string> $puzzleIds
     */
    private function night(int $week, int $day, array $puzzleIds): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $first = $entityManager->find(CompetitionRound::class, LeagueFixture::round('a', 'competitive', 1));
        self::assertNotNull($first);
        $roundId = Uuid::uuid7();
        $this->messageBus->dispatch(new AddCompetitionRound(
            roundId: $roundId,
            competitionId: LeagueFixture::VENUE_A,
            name: sprintf('Night %d-%d', $week, $day),
            minutesLimit: 90,
            startsAt: $first->startsAt->modify(sprintf('+%d days', ($week - 1) * 7 + $day)),
            timezone: 'UTC',
            badgeBackgroundColor: null,
            badgeTextColor: null,
            category: RoundCategory::Duo,
        ));
        $round = $entityManager->find(CompetitionRound::class, $roundId);
        self::assertNotNull($round);

        foreach ($puzzleIds as $puzzleId) {
            $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
            self::assertNotNull($puzzle);
            $entityManager->persist(new CompetitionRoundPuzzle(Uuid::uuid7(), $round, $puzzle));
        }

        $entityManager->flush();
        $this->clear();

        return $roundId->toString();
    }

    /**
     * @param list<string> $roundIds into Competitive, "Choose for me"
     */
    private function add(array $roundIds): mixed
    {
        $envelope = $this->messageBus->dispatch(new AddRoundsToLeague(
            LeagueFixture::LEAGUE_PAIRS,
            array_map(static fn (string $roundId): LeagueRoundToAdd => new LeagueRoundToAdd(new LeagueWeekRoundSetting($roundId, LeagueFixture::LEAGUE_DIVISION_COMPETITIVE)), $roundIds),
            null,
        ));
        $this->clear();

        return $envelope->last(HandledStamp::class)?->getResult();
    }

    private function weekOf(string $roundId): string
    {
        $weekId = $this->connection->fetchOne('SELECT week_id::text FROM league_week_round WHERE round_id = :id', ['id' => $roundId]);
        self::assertIsString($weekId);

        return $weekId;
    }

    private function startsOn(int $week): DateTimeImmutable
    {
        $startsOn = $this->connection->fetchOne('SELECT starts_on FROM league_week WHERE id = :id', ['id' => LeagueFixture::week($week)]);
        self::assertIsString($startsOn);

        return new DateTimeImmutable($startsOn);
    }
}
