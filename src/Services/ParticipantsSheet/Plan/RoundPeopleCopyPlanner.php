<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantsSheet\Plan;

use SpeedPuzzling\Web\Results\RoundPeople\AddedRoundPerson;
use SpeedPuzzling\Web\Results\RoundPeople\RoundPeopleOfRound;
use SpeedPuzzling\Web\Results\RoundPeople\SkippedRoundPeople;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\SiteSnapshot;
use SpeedPuzzling\Web\Value\ParticipantImportRound;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPeopleSkipReason as Reason;
use SpeedPuzzling\Web\Value\SheetChange;

/**
 * Who of a round's pairs/teams is missing in the same pair/team of another round (CopyRoundPeople) - pure, over the
 * event as the sheet's planner reads it.
 *
 * Which pair/team there is the same one:
 * 1. the one a member of it is in. Members in several there: the single one of them with the pair's/team's name, else
 *    nobody is added (PeopleApart);
 * 2. without any member in a pair/team there: the one with the same name (ParticipantNameKey), when it is the only one of
 *    that name in both rounds (SameName otherwise). Nothing without a name.
 * Two pairs/teams of the round that lead to the same one there: the one sharing a member beats one matched by name alone,
 * else nobody is added for either (TwoMatch).
 *
 * Then its missing people: not those in another pair/team there (InAnotherTeam), nobody into a full one (Full), and nobody
 * at all when there are more of them than free places (NotEnoughPlaces). Places: 2 in a pair, the organiser's team size of a
 * team round; a team round without one has no limit. People removed from the event count nowhere.
 *
 * @phpstan-type Person array{id: string, name: string}
 * @phpstan-type RoundTeam array{id: string, label: string, nameKey: null|string, members: array<string, Person>}
 */
final readonly class RoundPeopleCopyPlanner
{
    /** @var array<string, Person> participants who are not removed */
    private array $people;

    public function __construct(
        private SiteSnapshot $site,
    ) {
        $people = [];

        foreach ($site->participants as $participant) {
            if ($participant['deletedAt'] === null) {
                $people[$participant['id']] = ['id' => $participant['id'], 'name' => $participant['name']];
            }
        }

        $this->people = $people;
    }

    /**
     * @param null|list<string> $onlyParticipantIds
     */
    public function plan(ParticipantImportRound $source, ParticipantImportRound $target, null|array $onlyParticipantIds = null): RoundPeopleOfRound
    {
        $sourceTeams = $this->teamsOf($source->id);
        $targetTeams = $this->teamsOf($target->id);
        $only = $onlyParticipantIds !== null ? array_fill_keys($onlyParticipantIds, true) : null;

        $skipped = [];
        /** @var array<string, array<string, bool>> $claims target team id => source team id => shares a member */
        $claims = [];

        foreach ($sourceTeams as $team) {
            if ($team['members'] === []) {
                continue;
            }

            $match = $this->match($team, $sourceTeams, $targetTeams);

            if ($match instanceof Reason) {
                $skipped[] = $this->skip($match, $team, $team['members']);
            } else {
                $claims[$match['teamId']][$team['id']] = $match['sharesMember'];
            }
        }

        $added = [];

        foreach ($claims as $targetTeamId => $claimedBy) {
            $sharing = array_keys(array_filter($claimedBy));
            $winner = count($claimedBy) === 1 ? array_key_first($claimedBy) : (count($sharing) === 1 ? $sharing[0] : null);

            foreach (array_keys($claimedBy) as $sourceTeamId) {
                $team = $sourceTeams[$sourceTeamId];

                if ($sourceTeamId !== $winner) {
                    $skipped[] = $this->skip(Reason::TwoMatch, $team, $team['members'], $targetTeamId);

                    continue;
                }

                [$people, $left] = $this->missing($team, $targetTeams, $targetTeams[$targetTeamId], $target, $only);
                $added = [...$added, ...$people];
                $skipped = [...$skipped, ...$left];
            }
        }

        if ($only !== null) {
            $skipped = array_filter($skipped, static fn (SkippedRoundPeople $skip): bool => array_any($skip->people, static fn (array $person): bool => isset($only[$person['participantId']])));
        }

        $order = static fn (string $team, string $person, string $id): array => [mb_strtolower($team), mb_strtolower($person), $id];
        usort($added, static fn (AddedRoundPerson $a, AddedRoundPerson $b): int => $order($a->teamLabel, $a->name, $a->participantId) <=> $order($b->teamLabel, $b->name, $b->participantId));
        usort($skipped, static fn (SkippedRoundPeople $a, SkippedRoundPeople $b): int => $order($a->teamLabel, $a->people[0]['name'] ?? '', $a->sourceTeamId) <=> $order($b->teamLabel, $b->people[0]['name'] ?? '', $b->sourceTeamId));

        return new RoundPeopleOfRound($target->id, $target->name, $added, $skipped);
    }

    /**
     * @param RoundTeam $team
     * @param array<string, RoundTeam> $sourceTeams
     * @param array<string, RoundTeam> $targetTeams
     * @return Reason|array{teamId: string, sharesMember: bool}
     */
    private function match(array $team, array $sourceTeams, array $targetTeams): Reason|array
    {
        $sharing = array_filter($targetTeams, static fn (array $candidate): bool => array_intersect_key($candidate['members'], $team['members']) !== []);

        if (count($sharing) === 1) {
            return ['teamId' => (string) array_key_first($sharing), 'sharesMember' => true];
        }

        $sameName = static fn (array $candidate): bool => $team['nameKey'] !== null && $candidate['nameKey'] === $team['nameKey'];

        if ($sharing !== []) {
            $named = array_filter($sharing, $sameName);

            return count($named) === 1 ? ['teamId' => (string) array_key_first($named), 'sharesMember' => true] : Reason::PeopleApart;
        }

        $named = array_filter($targetTeams, $sameName);

        if ($named === []) {
            return Reason::NotThere;
        }

        return count($named) === 1 && count(array_filter($sourceTeams, $sameName)) === 1
            ? ['teamId' => (string) array_key_first($named), 'sharesMember' => false]
            : Reason::SameName;
    }

    /**
     * @param RoundTeam $team
     * @param array<string, RoundTeam> $targetTeams
     * @param RoundTeam $targetTeam
     * @param null|array<string, true> $only
     * @return array{list<AddedRoundPerson>, list<SkippedRoundPeople>}
     */
    private function missing(array $team, array $targetTeams, array $targetTeam, ParticipantImportRound $target, null|array $only): array
    {
        $skipped = [];
        $missing = [];
        $inTheRound = [];

        foreach ($this->site->entries as $entry) {
            if ($entry['roundId'] === $target->id) {
                $inTheRound[$entry['participantId']] = true;
            }
        }

        foreach (array_diff_key($team['members'], $targetTeam['members']) as $personId => $person) {
            if ($only !== null && !isset($only[$personId])) {
                continue;
            }

            $other = array_find($targetTeams, static fn (array $candidate): bool => isset($candidate['members'][$personId]));

            if ($other !== null) {
                $skipped[] = $this->skip(Reason::InAnotherTeam, $team, [$person], $targetTeam['id'], $other['label']);
            } else {
                $missing[] = $person;
            }
        }

        if ($missing === []) {
            return [[], $skipped];
        }

        $places = $target->category === RoundCategory::Duo ? 2 : $target->teamSize;
        $free = $places !== null ? $places - count($targetTeam['members']) : count($missing);

        if ($free < count($missing)) {
            $skipped[] = $this->skip($free <= 0 ? Reason::Full : Reason::NotEnoughPlaces, $team, $missing, $targetTeam['id']);

            return [[], $skipped];
        }

        $added = array_map(fn (array $person): AddedRoundPerson => new AddedRoundPerson(
            participantId: $person['id'],
            name: $person['name'],
            sourceTeamId: $team['id'],
            teamId: $targetTeam['id'],
            teamLabel: $targetTeam['label'],
            from: isset($inTheRound[$person['id']]) ? SheetChange::IN : SheetChange::OUT,
            teamHasResult: $this->site->teamHasOfficialResult($targetTeam['id']),
        ), $missing);

        return [$added, $skipped];
    }

    /**
     * @param RoundTeam $team
     * @param array<Person> $people
     */
    private function skip(Reason $reason, array $team, array $people, null|string $targetTeamId = null, null|string $other = null): SkippedRoundPeople
    {
        $list = array_map(static fn (array $person): array => ['participantId' => $person['id'], 'name' => $person['name']], array_values($people));
        usort($list, static fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['participantId']] <=> [mb_strtolower($b['name']), $b['participantId']]);

        return new SkippedRoundPeople($reason, $team['id'], $team['label'], $list, $targetTeamId, $other);
    }

    /**
     * @return array<string, RoundTeam>
     */
    private function teamsOf(string $roundId): array
    {
        $members = [];

        foreach ($this->site->entries as $entry) {
            if ($entry['roundId'] === $roundId && $entry['teamId'] !== null && isset($this->people[$entry['participantId']])) {
                $members[$entry['teamId']][$entry['participantId']] = $this->people[$entry['participantId']];
            }
        }

        $teams = [];

        foreach ($this->site->teams as $team) {
            if ($team['roundId'] !== $roundId) {
                continue;
            }

            $people = $members[$team['id']] ?? [];
            $names = array_column($people, 'name');
            sort($names);
            $key = $team['name'] !== null ? ParticipantNameKey::of($team['name']) : '';

            $teams[$team['id']] = [
                'id' => $team['id'],
                'label' => $team['name'] ?? implode(', ', $names),
                'nameKey' => $key !== '' ? $key : null,
                'members' => $people,
            ];
        }

        return $teams;
    }
}
