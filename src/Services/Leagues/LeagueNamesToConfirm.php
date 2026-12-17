<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Query\GetParticipantsToConfirm;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNamesToConfirmList;
use SpeedPuzzling\Web\Results\LeagueManage\ParticipantToConfirm;

/**
 * Whom a league's organiser may confirm (docs/features/leagues/puzzle-plan.md "Confirming a picked name"): players who
 * picked their own names from an event's list. A person of an event the viewer may not COMPETITION_EDIT is never named.
 */
readonly final class LeagueNamesToConfirm
{
    public function __construct(
        private GetParticipantsToConfirm $getParticipantsToConfirm,
        private LeagueHomeAccess $leagueHomeAccess,
    ) {
    }

    /**
     * @param array<string, list<string>> $toConfirm team id => participant ids (LeagueIdentity::participantsToConfirm())
     * @param array<string, string> $teamNames
     */
    public function ofTeams(array $toConfirm, array $teamNames, string $viewerPlayerId): LeagueNamesToConfirmList
    {
        $people = $this->getParticipantsToConfirm->byIds(array_values(array_unique(array_merge(...array_values($toConfirm)))));
        $rows = [];
        $others = [];

        foreach ($toConfirm as $teamId => $participantIds) {
            $own = [];
            $foreign = [];

            foreach ($participantIds as $participantId) {
                $person = $people[$participantId] ?? null;

                if ($person === null) {
                    continue;
                }

                if ($this->mayConfirm($person, $viewerPlayerId)) {
                    $own[$person->playerId . '|' . $person->name][] = $person;
                } else {
                    $foreign[$person->playerId] = true;
                }
            }

            foreach ($own as $same) {
                $rows[] = ['teamId' => $teamId, 'teamName' => $teamNames[$teamId] ?? '', 'people' => $same];
                unset($foreign[$same[0]->playerId]);
            }

            $others += $foreign;
        }

        usort($rows, static fn (array $one, array $other): int => [mb_strtolower($one['teamName']), $one['people'][0]->name] <=> [mb_strtolower($other['teamName']), $other['people'][0]->name]);

        return new LeagueNamesToConfirmList(count($toConfirm), $rows, count($others));
    }

    /**
     * @param list<string> $participantIds
     * @return array<string, ParticipantToConfirm> by participant id - only of the viewer's own events
     */
    public function ofParticipants(array $participantIds, string $viewerPlayerId): array
    {
        return array_filter(
            $this->getParticipantsToConfirm->byIds($participantIds),
            fn (ParticipantToConfirm $person): bool => $this->mayConfirm($person, $viewerPlayerId),
        );
    }

    private function mayConfirm(ParticipantToConfirm $person, string $viewerPlayerId): bool
    {
        return $this->leagueHomeAccess->canEditCompetition($viewerPlayerId, $person->competitionId);
    }
}
