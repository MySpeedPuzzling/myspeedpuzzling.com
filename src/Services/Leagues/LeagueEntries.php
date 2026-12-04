<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueLinkRefused;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRoundRepository;
use SpeedPuzzling\Web\Repository\CompetitionTeamRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Value\RoundEntryRef;

/**
 * An entry of a league round as the league's own writes reference it (LinkLeagueEntry, AddLeagueEntrantsFromEntries):
 * a solo entry (`participant_round:<id>`) or a pair/team entry (`team:<id>`) of a round the league holds, and the
 * people in it. Reads only - nothing of an event is written.
 */
readonly final class LeagueEntries
{
    public function __construct(
        private CompetitionParticipantRoundRepository $competitionParticipantRoundRepository,
        private CompetitionTeamRepository $competitionTeamRepository,
        private LeagueWeekRoundRepository $leagueWeekRoundRepository,
    ) {
    }

    /**
     * @return array{null|CompetitionParticipantRound, null|CompetitionTeam} exactly one set
     *
     * @throws LeagueInputRefused no such entry
     * @throws LeagueLinkRefused NOT_IN_LEAGUE - its round is in none of the league's weeks
     */
    public function inLeague(League $league, RoundEntryRef $entry): array
    {
        if ($entry->isTeam()) {
            $team = $this->competitionTeamRepository->find($entry->id) ?? throw new LeagueInputRefused('entry', LeagueInputRefused::UNKNOWN);
            $participantRound = null;
            $round = $team->round;
        } else {
            $participantRound = $this->competitionParticipantRoundRepository->find($entry->id) ?? throw new LeagueInputRefused('entry', LeagueInputRefused::UNKNOWN);
            $team = null;
            $round = $participantRound->round;
        }

        if ($this->roundInLeague($league, $round) === false) {
            throw new LeagueLinkRefused(LeagueLinkRefused::NOT_IN_LEAGUE);
        }

        return [$participantRound, $team];
    }

    /**
     * The people of the entry - removed (soft-deleted) participants left out. Empty for a team row without people.
     *
     * @return list<CompetitionParticipant>
     */
    public function people(null|CompetitionParticipantRound $participantRound, null|CompetitionTeam $team): array
    {
        $entries = $team !== null ? $this->competitionParticipantRoundRepository->findByTeam($team) : ($participantRound !== null ? [$participantRound] : []);
        $people = [];

        foreach ($entries as $entry) {
            if ($entry->participant->isDeleted() === false) {
                $people[$entry->participant->id->toString()] = $entry->participant;
            }
        }

        return array_values($people);
    }

    private function roundInLeague(League $league, CompetitionRound $round): bool
    {
        foreach ($this->leagueWeekRoundRepository->ofLeague($league) as $weekRound) {
            if ($weekRound->round->id->equals($round->id)) {
                return true;
            }
        }

        return false;
    }
}
