<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\ParticipantsSheet;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SpeedPuzzling\Web\Results\RoundPeople\AddedRoundPerson;
use SpeedPuzzling\Web\Results\RoundPeople\SkippedRoundPeople;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\SiteSnapshot;
use SpeedPuzzling\Web\Services\ParticipantsSheet\Plan\RoundPeopleCopyPlanner;
use SpeedPuzzling\Web\Value\ParticipantImportRound;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * Which pair/team of another round is the same one, and who of it is missing there - two rounds written as
 * `key => [name, members]`; a target key `-` holds the people in the round without a pair/team.
 */
final class RoundPeopleCopyPlannerTest extends TestCase
{
    /**
     * @param array<string, array{null|string, list<string>}> $source
     * @param array<string, array{null|string, list<string>}> $target
     * @param list<string> $added "person → team" or "person → team (in)"
     * @param list<string> $skipped "reason: people" or "reason: people (other)"
     * @param null|list<string> $only
     */
    #[DataProvider('provideRounds')]
    public function testPeopleAreCarriedToTheSameTeam(
        array $source,
        array $target,
        array $added,
        array $skipped = [],
        RoundCategory $category = RoundCategory::Duo,
        null|int $teamSize = null,
        null|array $only = null,
    ): void {
        $sourceRound = new ParticipantImportRound('week-3', 'Week 3', $category, $teamSize);
        $targetRound = new ParticipantImportRound('week-4', 'Week 4', $category, $teamSize);

        $plan = (new RoundPeopleCopyPlanner(self::site([$sourceRound, $targetRound], $source, $target)))->plan($sourceRound, $targetRound, $only);

        self::assertSame('week-4', $plan->roundId);
        self::assertSame($added, array_map(
            static fn (AddedRoundPerson $person): string => $person->name . ' → ' . $person->teamId . ($person->from === 'in' ? ' (in)' : '') . ($person->teamHasResult ? ' (result)' : ''),
            $plan->added,
        ));
        self::assertSame($skipped, array_map(
            static fn (SkippedRoundPeople $skip): string => $skip->reason->value . ': ' . implode(', ', array_column($skip->people, 'name')) . ($skip->other !== null ? ' (' . $skip->other . ')' : ''),
            $plan->skipped,
        ));
    }

    /**
     * @return iterable<string, array<string, mixed>>
     */
    public static function provideRounds(): iterable
    {
        yield 'the partner joins the captain, whatever the pairs are called' => [
            'source' => ['s1' => ['Tea & Tiles', ['Ada', 'Robin']], 's2' => [null, ['Ben', 'Cleo']]],
            'target' => ['t1' => ['Tiles', ['Ada']], 't2' => [null, ['Ben']]],
            'added' => ['Cleo → t2', 'Robin → t1'],
        ];
        yield 'everybody is there already' => [
            'source' => ['s1' => ['Edges', ['Ada', 'Robin']]],
            'target' => ['t1' => ['Edges', ['Ada', 'Robin']]],
            'added' => [],
        ];
        yield 'fewer people here than there: nothing is taken away' => [
            'source' => ['s1' => ['Edges', ['Ada']]],
            'target' => ['t1' => ['Edges', ['Ada', 'Robin']]],
            'added' => [],
        ];
        yield 'by the name when nobody is in a pair there - case and accents do not matter' => [
            'source' => ['s1' => ['Žluté Kostky', ['Ada', 'Robin']]],
            'target' => ['t1' => ['zlute  kostky', []]],
            'added' => ['Ada → t1', 'Robin → t1'],
        ];
        yield 'a member decides before the name' => [
            'source' => ['s1' => ['Edges', ['Ada', 'Robin']]],
            'target' => ['t1' => ['Corners', ['Ada']], 't2' => ['Edges', ['Dan']]],
            'added' => ['Robin → t1'],
        ];
        yield 'somebody in the round without a pair is put into it' => [
            'source' => ['s1' => ['Edges', ['Ada', 'Robin']]],
            'target' => ['t1' => ['Edges', ['Ada']], '-' => [null, ['Robin']]],
            'added' => ['Robin → t1 (in)'],
        ];
        yield 'a pair with a result gets its partner too' => [
            'source' => ['s1' => ['Edges', ['Ada', 'Robin']]],
            'target' => ['result' => ['Edges', ['Ada']]],
            'added' => ['Robin → result (result)'],
        ];
        yield 'the pair does not play there' => [
            'source' => ['s1' => ['Edges', ['Ada', 'Robin']], 's2' => [null, ['Ben', 'Cleo']]],
            'target' => ['t1' => ['Corners', ['Dan']], 't2' => [null, []]],
            'added' => [],
            'skipped' => ['not_there: Ben, Cleo', 'not_there: Ada, Robin'],
        ];
        yield 'the partner plays with somebody else there' => [
            'source' => ['s1' => ['Edges', ['Ada', 'Robin']]],
            'target' => ['t1' => ['Edges', ['Ada']], 't2' => ['Corners', ['Robin']]],
            'added' => [],
            'skipped' => ['in_another_team: Robin (Corners)'],
        ];
        yield 'full' => [
            'source' => ['s1' => ['Edges', ['Ada', 'Robin']]],
            'target' => ['t1' => ['Edges', ['Ada', 'Dan']]],
            'added' => [],
            'skipped' => ['full: Robin'],
        ];
        yield 'more people than places: nobody is picked' => [
            'source' => ['s1' => ['Edges', ['Ada', 'Ben', 'Cleo', 'Dan']]],
            'target' => ['t1' => ['Edges', ['Ada', 'Eva']]],
            'added' => [],
            'skipped' => ['not_enough_places: Ben, Cleo, Dan'],
            'category' => RoundCategory::Team,
            'teamSize' => 4,
        ];
        yield 'a team round without a size has no limit' => [
            'source' => ['s1' => ['Edges', ['Ada', 'Ben', 'Cleo', 'Dan']]],
            'target' => ['t1' => ['Edges', ['Ada', 'Eva']]],
            'added' => ['Ben → t1', 'Cleo → t1', 'Dan → t1'],
            'skipped' => [],
            'category' => RoundCategory::Team,
        ];
        yield 'the name is there twice' => [
            'source' => ['s1' => ['Edges', ['Ada', 'Robin']]],
            'target' => ['t1' => ['Edges', []], 't2' => ['edges', ['Dan']]],
            'added' => [],
            'skipped' => ['same_name: Ada, Robin'],
        ];
        yield 'the name is here twice' => [
            'source' => ['s1' => ['Edges', ['Ada', 'Robin']], 's2' => ['Edges', ['Ben', 'Cleo']]],
            'target' => ['t1' => ['Edges', []]],
            'added' => [],
            'skipped' => ['same_name: Ada, Robin', 'same_name: Ben, Cleo'],
        ];
        yield 'two pairs whose people mixed there' => [
            'source' => ['s1' => ['Edges', ['Ada', 'Robin']], 's2' => ['Corners', ['Ben', 'Cleo']]],
            'target' => ['t1' => ['Mixed', ['Ada', 'Ben']]],
            'added' => [],
            'skipped' => ['two_match: Ben, Cleo', 'two_match: Ada, Robin'],
        ];
        yield 'a member beats a pair that only has the name' => [
            'source' => ['s1' => ['Edges', ['Ada', 'Robin']], 's2' => ['Corners', ['Ben', 'Cleo']]],
            'target' => ['t1' => ['Corners', ['Ada']]],
            'added' => ['Robin → t1'],
            'skipped' => ['two_match: Ben, Cleo'],
        ];
        yield 'only the person asked about' => [
            'source' => ['s1' => ['Edges', ['Ada', 'Ben', 'Cleo']], 's2' => ['Corners', ['Dan', 'Eva']]],
            'target' => ['t1' => ['Edges', ['Ada']]],
            'added' => ['Cleo → t1'],
            'skipped' => [],
            'category' => RoundCategory::Team,
            'teamSize' => 4,
            'only' => ['Cleo'],
        ];
        yield 'people removed from the event count nowhere' => [
            'source' => ['s1' => ['Edges', ['Ada', 'Gone-Robin']], 's2' => ['Corners', ['Ben', 'Cleo']]],
            'target' => ['t1' => ['Edges', ['Ada']], 't2' => ['Corners', ['Ben', 'Gone-Dan']]],
            'added' => ['Cleo → t2'],
        ];
    }

    public function testMembersInSeveralTeamsThere(): void
    {
        $round = static fn (string $id): ParticipantImportRound => new ParticipantImportRound($id, $id, RoundCategory::Team, 4);
        $source = ['s1' => ['Edges', ['Ada', 'Ben', 'Cleo']]];

        // The one with the name is it; whoever is in another one stays there
        $plan = (new RoundPeopleCopyPlanner(self::site([$round('week-3'), $round('week-4')], $source, [
            't1' => ['Edges', ['Ada']],
            't2' => ['Corners', ['Ben']],
        ])))->plan($round('week-3'), $round('week-4'));
        self::assertSame(['Cleo'], array_map(static fn (AddedRoundPerson $person): string => $person->name, $plan->added));
        self::assertCount(1, $plan->skipped);
        self::assertSame(['in_another_team', 'Corners', 't1'], [$plan->skipped[0]->reason->value, $plan->skipped[0]->other, $plan->skipped[0]->targetTeamId]);

        // None has the name: not decided
        $plan = (new RoundPeopleCopyPlanner(self::site([$round('week-3'), $round('week-4')], $source, [
            't1' => ['Tiles', ['Ada']],
            't2' => ['Corners', ['Ben']],
        ])))->plan($round('week-3'), $round('week-4'));
        self::assertSame([], $plan->added);
        self::assertSame('people_apart', $plan->skipped[0]->reason->value);
    }

    /**
     * @param list<ParticipantImportRound> $rounds
     * @param array<string, array{null|string, list<string>}> $source
     * @param array<string, array{null|string, list<string>}> $target
     */
    private static function site(array $rounds, array $source, array $target): SiteSnapshot
    {
        $participants = [];
        $entries = [];
        $teams = [];

        foreach ([[$rounds[0], $source], [$rounds[1], $target]] as [$round, $roundTeams]) {
            foreach ($roundTeams as $teamId => [$name, $members]) {
                if ($teamId !== '-') {
                    $teams[$teamId] = ['id' => $teamId, 'roundId' => $round->id, 'name' => $name, 'divisionId' => null];
                }

                foreach ($members as $member) {
                    $participants[$member] = [
                        'id' => $member,
                        'name' => $member,
                        'country' => null,
                        'externalId' => null,
                        'playerId' => null,
                        'playerName' => null,
                        'deletedAt' => str_starts_with($member, 'Gone-') ? new DateTimeImmutable('2026-01-01 10:00:00') : null,
                        'selfJoined' => false,
                        'organizerNote' => null,
                        'registrationStatus' => null,
                    ];
                    $entries[] = [
                        'id' => $round->id . $member,
                        'participantId' => $member,
                        'roundId' => $round->id,
                        'teamId' => $teamId !== '-' ? $teamId : null,
                        'ownOfficialData' => false,
                        'divisionId' => null,
                    ];
                }
            }
        }

        return new SiteSnapshot('event', $rounds, array_values($participants), $entries, $teams, [], [], 'v1', officialTeams: ['result' => true]);
    }
}
