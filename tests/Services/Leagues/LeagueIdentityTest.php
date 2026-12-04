<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Leagues;

use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\League\LeagueEntryResolution;
use SpeedPuzzling\Web\Services\Leagues\LeagueMakeUpWeek;
use SpeedPuzzling\Web\Value\League\LeagueIdentity;

/**
 * Who is which team (plan §3.3) and the week of a make-up (§3.2.2) - pure, made-up ids: teams `red` + `blue` in
 * division `pro`, `green` in `fun`.
 */
final class LeagueIdentityTest extends TestCase
{
    private const array TEAMS = [
        'red' => ['divisionId' => 'pro', 'removed' => false],
        'blue' => ['divisionId' => 'pro', 'removed' => false],
        'green' => ['divisionId' => 'fun', 'removed' => false],
        'grey' => ['divisionId' => 'pro', 'removed' => true],
    ];

    public function testLinkThenTicketThenTheSameMspPlayer(): void
    {
        $identity = new LeagueIdentity(
            participants: [
                'p-link' => ['playerId' => null, 'ticket' => 't-blue'],
                'p-ticket' => ['playerId' => 'player-1', 'ticket' => 't-red'],
                'p-same-player' => ['playerId' => 'player-1', 'ticket' => null],
                'p-nobody' => ['playerId' => null, 'ticket' => null],
            ],
            links: [['participantId' => 'p-link', 'entrantId' => 'red', 'linked' => true, 'substitute' => false]],
            tickets: ['t-red' => 'red', 't-blue' => 'blue'],
            entryLinks: [],
            teams: self::TEAMS,
        );

        // (a) beats (b) in the same division
        self::assertSame([['entrantId' => 'red', 'substitute' => false]], $identity->teamsOf('p-link'));
        self::assertSame([['entrantId' => 'red', 'substitute' => false]], $identity->teamsOf('p-ticket'));
        // (c): the same MSP player as a participant resolved by its ticket
        self::assertSame([['entrantId' => 'red', 'substitute' => false]], $identity->teamsOf('p-same-player'));
        self::assertSame([], $identity->teamsOf('p-nobody'));

        $pair = $identity->resolve('team:x', ['p-same-player', 'p-nobody'], ['pro']);
        self::assertEquals(new LeagueEntryResolution(LeagueEntryResolution::TEAM, 'red', unlinkedParticipantIds: ['p-nobody']), $pair);
        self::assertSame(LeagueEntryResolution::UNLINKED, $identity->resolve('team:y', ['p-nobody'], ['pro'])->outcome);
        // Both members resolve to red (p-link's own ticket names blue, but its link wins) - one team, no conflict
        self::assertSame('red', $identity->resolve('team:z', ['p-ticket', 'p-link'], ['pro'])->entrantId);
    }

    public function testARefusalVetoesDerivedLinksAndASubstituteLinkSeedsNothing(): void
    {
        $identity = new LeagueIdentity(
            participants: [
                'p-ticket' => ['playerId' => 'player-1', 'ticket' => 't-red'],
                'p-same-player' => ['playerId' => 'player-1', 'ticket' => null],
                'p-sub' => ['playerId' => 'player-2', 'ticket' => null],
                'p-sub-elsewhere' => ['playerId' => 'player-2', 'ticket' => null],
            ],
            links: [
                ['participantId' => 'p-same-player', 'entrantId' => 'red', 'linked' => false, 'substitute' => false],
                ['participantId' => 'p-sub', 'entrantId' => 'blue', 'linked' => true, 'substitute' => true],
            ],
            tickets: ['t-red' => 'red'],
            entryLinks: [],
            teams: self::TEAMS,
        );

        self::assertSame([], $identity->teamsOf('p-same-player'), 'refused vetoes (c)');
        self::assertSame([['entrantId' => 'blue', 'substitute' => true]], $identity->teamsOf('p-sub'));
        self::assertSame([], $identity->teamsOf('p-sub-elsewhere'), 'a substitute link does not seed (c)');
        self::assertEquals(new LeagueEntryResolution(LeagueEntryResolution::TEAM, 'blue', withSubstitute: true), $identity->resolve('participant_round:s', ['p-sub'], ['pro']));
    }

    public function testDivisionsConflictsOverridesAndRemovedTeams(): void
    {
        $identity = new LeagueIdentity(
            participants: [
                'p-red' => ['playerId' => null, 'ticket' => 't-red'],
                'p-blue' => ['playerId' => null, 'ticket' => 't-blue'],
                // One person, a team in each division
                'p-both' => ['playerId' => null, 'ticket' => null],
                'p-grey' => ['playerId' => null, 'ticket' => 't-grey'],
            ],
            links: [
                ['participantId' => 'p-both', 'entrantId' => 'red', 'linked' => true, 'substitute' => false],
                ['participantId' => 'p-both', 'entrantId' => 'green', 'linked' => true, 'substitute' => false],
            ],
            tickets: ['t-red' => 'red', 't-blue' => 'blue', 't-grey' => 'grey'],
            entryLinks: [
                'team:override' => ['entrantId' => 'blue', 'substitute' => true, 'weekId' => 'w2'],
                'team:not-in-league' => ['entrantId' => null, 'substitute' => false, 'weekId' => null],
            ],
            teams: self::TEAMS,
        );

        // The round is mapped to `fun` that week: p-both counts for green only
        self::assertSame('green', $identity->resolve('participant_round:a', ['p-both'], ['fun'])->entrantId);
        self::assertSame('red', $identity->resolve('team:b', ['p-both', 'p-red'], ['pro'])->entrantId);
        self::assertEquals(new LeagueEntryResolution(LeagueEntryResolution::CONFLICT, conflictEntrantIds: ['red', 'blue']), $identity->resolve('team:c', ['p-red', 'p-blue'], ['pro']));
        self::assertEquals(new LeagueEntryResolution(LeagueEntryResolution::WRONG_DIVISION, 'red'), $identity->resolve('team:d', ['p-red'], ['fun']));
        self::assertEquals(new LeagueEntryResolution(LeagueEntryResolution::REMOVED_TEAM, 'grey'), $identity->resolve('team:e', ['p-grey'], ['pro']));
        // (0) the entry override wins - even over the members' own teams
        self::assertEquals(new LeagueEntryResolution(LeagueEntryResolution::TEAM, 'blue', true, 'w2'), $identity->resolve('team:override', ['p-red'], ['pro']));
        self::assertSame(LeagueEntryResolution::NOT_IN_LEAGUE, $identity->resolve('team:not-in-league', ['p-red'], ['pro'])->outcome);
        // A team row without people resolves only through an override
        self::assertSame(LeagueEntryResolution::UNLINKED, $identity->resolve('team:empty', [], ['pro'])->outcome);

        // A shared round mapped to both divisions: p-both brings {red, green}, p-red {red} - the team both share wins
        self::assertEquals(new LeagueEntryResolution(LeagueEntryResolution::TEAM, 'red'), $identity->resolve('team:shared', ['p-both', 'p-red'], ['pro', 'fun']));
        // ...an unlinked member does not empty the shared set
        self::assertSame('red', $identity->resolve('team:shared-2', ['p-both', 'p-red', 'p-nobody'], ['pro', 'fun'])->entrantId);
        // Alone, p-both stays a conflict there (the override resolves it); members sharing no team too
        self::assertEquals(new LeagueEntryResolution(LeagueEntryResolution::CONFLICT, conflictEntrantIds: ['red', 'green']), $identity->resolve('participant_round:shared', ['p-both'], ['pro', 'fun']));
        self::assertSame(LeagueEntryResolution::CONFLICT, $identity->resolve('team:no-shared', ['p-red', 'p-blue'], ['pro', 'fun'])->outcome);
    }

    public function testTheWeekOfAMakeUp(): void
    {
        $positions = ['w1' => 1, 'w2' => 2, 'w3' => 3];
        $puzzles = ['w1' => ['puzzle-a'], 'w2' => ['puzzle-b'], 'w3' => ['puzzle-c']];

        // By the entry override
        self::assertSame('w1', LeagueMakeUpWeek::of('w3', 'w1', 'puzzle-c', $positions, $puzzles));
        // By the puzzle: a regular puzzle of exactly one earlier week
        self::assertSame('w2', LeagueMakeUpWeek::of('w3', null, 'puzzle-b', $positions, $puzzles));
        // By the mapping: the mapped week's own puzzle, an unknown puzzle, no puzzle, or a rotation pool
        self::assertSame('w3', LeagueMakeUpWeek::of('w3', null, 'puzzle-c', $positions, $puzzles));
        self::assertSame('w3', LeagueMakeUpWeek::of('w3', null, 'puzzle-z', $positions, $puzzles));
        self::assertSame('w3', LeagueMakeUpWeek::of('w3', null, null, $positions, $puzzles));
        self::assertSame('w3', LeagueMakeUpWeek::of('w3', null, 'puzzle-a', $positions, ['w1' => ['puzzle-a'], 'w2' => ['puzzle-a'], 'w3' => ['puzzle-b']]));
    }
}
