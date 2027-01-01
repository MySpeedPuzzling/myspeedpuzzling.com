<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use SpeedPuzzling\Web\Exceptions\WholeTeamRefused;
use SpeedPuzzling\Web\Message\LeaveWholeTeam;
use SpeedPuzzling\Web\Query\GetOwnWholeTeams;
use SpeedPuzzling\Web\Results\OwnWholeTeam;
use SpeedPuzzling\Web\Value\WholeTeamEndings;
use SpeedPuzzling\Web\Value\WholeTeamPage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Add or change rounds" with the tick off a round whose pair or team somebody looks after: the same question as in the window
 * (WholeTeamWindow), answered together with the other rounds
 */
readonly final class WholeTeamsGivenBack
{
    public function __construct(
        private GetOwnWholeTeams $getOwnWholeTeams,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @param list<string> $givenBack rounds whose tick they took off
     *
     * @throws WholeTeamRefused
     */
    public function read(Request $request, WholeTeamPage $page, array $givenBack): WholeTeamEndings
    {
        $teams = $givenBack !== [] ? array_filter($this->getOwnWholeTeams->ofPage($page), static fn (OwnWholeTeam $team): bool => $team->isWaiting === false && $team->isLedByReader()) : [];
        $endings = WholeTeamEndings::fromRequest($request, $teams, $givenBack);

        return $endings->refusal !== null ? throw new WholeTeamRefused($endings->refusal) : $endings;
    }

    /**
     * After the other rounds are changed: with this one gone the registration may end. Those are saved by then, so a refusal here is
     * no refusal of the form: the page says what is saved and what stayed
     *
     * @return bool false = a pair or team changed since read(), and is still theirs
     */
    public function handOver(WholeTeamPage $page, WholeTeamEndings $endings): bool
    {
        $isDone = true;

        foreach ($endings->handedOver as $roundId => $participantId) {
            try {
                $this->messageBus->dispatch(new LeaveWholeTeam($page->actor($roundId), $participantId));
            } catch (WholeTeamRefused) {
                $isDone = false;
            }
        }

        return $isDone;
    }
}
