<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ParticipantsSheet;

use SpeedPuzzling\Web\Query\GetLeagueParticipantEntrants;
use SpeedPuzzling\Web\Query\GetLeaguesOfRounds;
use SpeedPuzzling\Web\Results\League\LeagueEntryResolution;
use SpeedPuzzling\Web\Results\RoundPeople\AddedRoundPerson;
use SpeedPuzzling\Web\Results\RoundPeople\RoundPeopleOfRound;
use SpeedPuzzling\Web\Results\RoundPeople\SkippedRoundPeople;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\SiteSnapshot;
use SpeedPuzzling\Web\Value\League\LeagueIdentity;
use SpeedPuzzling\Web\Value\RoundPeopleSkipReason;

/**
 * Copied people never take a pair/team out of a league's table: a league reads an entry's team from its members (leagues/
 * README.md "Who is which team", J6), and an entry whose members belong to two league teams is left out of the week.
 * Somebody who would turn a pair's/team's entry into that is not added (RoundPeopleSkipReason::OtherLeagueTeam) - a
 * partner without a league team is, the entry stays the team's. Reads only; nothing for rounds of no league.
 */
final readonly class RoundPeopleLeagueGuard
{
    public function __construct(
        private GetLeaguesOfRounds $getLeaguesOfRounds,
        private GetLeagueParticipantEntrants $getLeagueParticipantEntrants,
    ) {
    }

    /**
     * @param list<RoundPeopleOfRound> $rounds
     * @return list<RoundPeopleOfRound>
     */
    public function keepLeagueTeams(array $rounds, SiteSnapshot $site): array
    {
        $roundIds = [];
        foreach ($rounds as $round) {
            if ($round->added !== []) {
                $roundIds[] = $round->roundId;
            }
        }

        $leagues = $this->getLeaguesOfRounds->ofRounds($roundIds);

        if ($leagues === []) {
            return $rounds;
        }

        $removed = [];
        foreach ($site->participants as $participant) {
            if ($participant['deletedAt'] !== null) {
                $removed[$participant['id']] = true;
            }
        }

        /** @var array<string, list<string>> $members team id => its people now */
        $members = [];
        foreach ($site->entries as $entry) {
            if ($entry['teamId'] !== null && !isset($removed[$entry['participantId']])) {
                $members[$entry['teamId']][] = $entry['participantId'];
            }
        }

        $identities = [];
        foreach (array_keys($leagues) as $leagueId) {
            $identities[$leagueId] = $this->getLeagueParticipantEntrants->read((string) $leagueId)['identity'];
        }

        return array_map(function (RoundPeopleOfRound $round) use ($leagues, $identities, $members): RoundPeopleOfRound {
            $added = [];
            $skipped = $round->skipped;

            foreach ($round->added as $person) {
                $league = null;

                foreach ($leagues as $leagueId => $facts) {
                    $divisionIds = $facts['rounds'][$round->roundId] ?? [];

                    if ($divisionIds !== [] && $this->takesTheEntryOut($identities[$leagueId], $person, $members[$person->teamId] ?? [], $divisionIds)) {
                        $league = $facts['name'];

                        break;
                    }
                }

                if ($league === null) {
                    $added[] = $person;
                    $members[$person->teamId][] = $person->participantId;
                } else {
                    $skipped[] = new SkippedRoundPeople(
                        RoundPeopleSkipReason::OtherLeagueTeam,
                        $person->sourceTeamId,
                        $person->teamLabel,
                        [['participantId' => $person->participantId, 'name' => $person->name]],
                        $person->teamId,
                        $league,
                    );
                }
            }

            return new RoundPeopleOfRound($round->roundId, $round->name, $added, $skipped);
        }, $rounds);
    }

    /**
     * @param list<string> $members
     * @param list<null|string> $divisionIds
     */
    private function takesTheEntryOut(LeagueIdentity $identity, AddedRoundPerson $person, array $members, array $divisionIds): bool
    {
        $entry = 'team:' . $person->teamId;
        $before = $identity->resolve($entry, $members, $divisionIds);
        $after = $identity->resolve($entry, [...$members, $person->participantId], $divisionIds);

        return $before->outcome !== $after->outcome
            && in_array($after->outcome, [LeagueEntryResolution::CONFLICT, LeagueEntryResolution::WRONG_DIVISION, LeagueEntryResolution::REMOVED_TEAM], true);
    }
}
