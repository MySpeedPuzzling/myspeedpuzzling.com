<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetOnlinePeople;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCamera;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Value\LiveKitIdentity;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * Who may receive a person's lounge camera on LiveKit (docs/features/online-competitions/venue-parts.md §4 "As built:
 * F2"), sent to their own page as `me.cameraViewers`: their page sets LiveKit's track subscription permission to these
 * ids besides whom the round lets watch it (the hosts, everybody while "Participants see each other" is on) - the SFU
 * refuses anybody else. LiveKit's server API cannot set a publisher's per-track permission (UpdateParticipant only
 * switches a participant's subscribing on or off as a whole), so the server decides the list and the page applies it.
 *
 * LiveKit's hall is one room per round, so only the people of the camera's round can be there. Of them, those who:
 * - may be in the lounge as far as the round goes: not still solving (the round's clock runs and they are not on its
 *   board - LoungeAccess::isStillSolving()'s rule); a person taken out cannot be in the room at all (their key is refused
 *   and their connections ended);
 * - have no block with the camera's person either way (with everybody in a pair or team with a blocked one -
 *   OnlinePeople::hiddenParticipants());
 * - would not see on this table a puzzle they have still to solve today (LoungeVenue::cameraHidesASecret()).
 * Nobody at all while the camera stays off for a round its person solved in advance (AdvanceCamera).
 * Each as `p:{id}` and `p:{id}:screen` (a second screen shows the lounge too). Refreshed with every venue read.
 */
final readonly class LoungeCameraViewers
{
    public function __construct(
        private OnlinePeopleDirectory $onlinePeopleDirectory,
        private OnlineBoard $onlineBoard,
        private LoungeVenue $loungeVenue,
        private GetOnlinePeople $getOnlinePeople,
        private AdvanceCamera $advanceCamera,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $blocked player ids the camera's person blocked
     * @return list<string>
     */
    public function of(LoungeDay $day, OnlineAccessContext $access, array $blocked): array
    {
        $round = $access->round;

        if ($round === null) {
            return [];
        }

        $roundId = strtolower($round->id->toString());
        $self = strtolower($access->participant->id->toString());
        $selfPlayer = $access->participant->player === null ? null : strtolower($access->participant->player->id->toString());
        $people = $this->onlinePeopleDirectory->of($access->competition->id->toString())['people'];
        $facts = $this->loungeVenue->roundFactsOf($day);

        // Still solving: the round's clock runs and they are not on its board
        $finished = null;

        if (RoundClock::fromRound($round, $this->clock->now())->status === RoundClock::RUNNING) {
            $finished = [];

            foreach ($this->onlineBoard->of($roundId)['rows'] ?? [] as $row) {
                foreach ($row['ids'] as $id) {
                    $finished[$id] = true;
                }
            }
        }

        $blockers = $selfPlayer === null ? [] : $this->getOnlinePeople->blockersOf($selfPlayer);
        $hidden = OnlinePeople::hiddenParticipants($people, $round, $selfPlayer, array_values(array_unique([...array_map(strtolower(...), $blocked), ...$blockers])));
        $ofTheDay = static fn (array $rounds): array => array_values(array_filter($rounds, static fn (string $id): bool => isset($facts[$id])));
        $ownRounds = [];

        foreach ($people as $row) {
            if ($row['id'] === $self) {
                if ($this->advanceCamera->staysOffFor($row) !== null) {
                    return [];
                }

                $ownRounds = $ofTheDay($row['rounds']);
            }
        }

        $viewers = [];

        foreach ($people as $row) {
            $id = $row['id'];

            if ($id === $self || !in_array($roundId, $row['rounds'], true) || isset($hidden[$id])) {
                continue;
            }

            if ($finished !== null && !isset($finished[$id])) {
                continue;
            }

            if (LoungeVenue::cameraHidesASecret($ownRounds, $ofTheDay($row['rounds']), $facts)) {
                continue;
            }

            $viewers[] = LiveKitIdentity::participant($id);
            $viewers[] = LiveKitIdentity::participantScreen($id);
        }

        sort($viewers);

        return $viewers;
    }
}
