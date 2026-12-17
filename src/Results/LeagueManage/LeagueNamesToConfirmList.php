<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

/**
 * The teams of a league whose only linked players picked their own names, for its puzzle plan's page
 * (LeagueNamesToConfirm).
 */
readonly final class LeagueNamesToConfirmList
{
    /**
     * @param list<array{teamId: string, teamName: string, people: non-empty-list<ParticipantToConfirm>}> $rows one per team, player and
     *     name; `people` = the same person on the list of each event the viewer may edit
     */
    public function __construct(
        public int $teams,
        public array $rows,
        // Players on the lists of other organisers' events only - counted, never named
        public int $ofOtherEvents,
    ) {
    }

    /**
     * Who "Confirm all" confirms: not a withheld profile and not a name another player asked for too.
     *
     * @return list<array{teamId: string, teamName: string, people: non-empty-list<ParticipantToConfirm>}>
     */
    public function clear(): array
    {
        return array_values(array_filter($this->rows, static fn (array $row): bool => array_all($row['people'], static fn (ParticipantToConfirm $person): bool => $person->isClear())));
    }
}
