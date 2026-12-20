<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCamera;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * The lounge's "Puzzle wall" (docs/features/online-competitions/venue-parts.md §4 "The puzzler's lounge", "As built:
 * F2"): those still solving, as one viewer may watch them - **the rule of the round's own strip**, nothing more: only the
 * viewer's own round (the round of their personal link), only while its clock runs, only with live video and "Participants
 * see each other" on (the get-ready page told them others may watch; LiveKit lets nobody else subscribe anyway), only
 * entrants without a standing finish on the live board (OnlineBoard). The viewer solved the same puzzle, so no secret
 * leaks; someone of another round never sees this round's puzzle cameras here. Whom the viewer blocked is left out, with
 * the rest of their pair or team (OnlinePeople::hiddenParticipants()), and the viewer's own line-up - and whose camera
 * stays off for a round solved in advance (AdvanceCamera).
 *
 * Typed source references, like every "who is shown" list (venue-parts.md §3 "Keep the door open").
 */
final readonly class LoungeWall
{
    public function __construct(
        private OnlineBoard $onlineBoard,
        private OnlinePeopleDirectory $onlinePeopleDirectory,
        private AdvanceCamera $advanceCamera,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $blocked player ids the viewer blocked
     * @return list<array{kind: string, id: string}>
     */
    public function forViewer(OnlineAccessContext $access, array $blocked): array
    {
        $round = $access->round;
        $settings = $access->onlineRound;

        if ($round === null || $settings === null || $settings->videoEnabled === false || $settings->participantsSeeEachOther === false) {
            return [];
        }

        if (RoundClock::fromRound($round, $this->clock->now())->status !== RoundClock::RUNNING) {
            return [];
        }

        $roundId = strtolower($round->id->toString());
        $finished = [];

        foreach ($this->onlineBoard->of($roundId)['rows'] ?? [] as $row) {
            foreach ($row['ids'] as $id) {
                $finished[$id] = true;
            }
        }

        $people = $this->onlinePeopleDirectory->of($access->competition->id->toString())['people'];
        $viewer = $access->participant->player?->id->toString();
        $hidden = OnlinePeople::hiddenParticipants($people, $round, $viewer === null ? null : strtolower($viewer), array_map(strtolower(...), $blocked));
        $self = strtolower($access->participant->id->toString());
        $ownTeam = null;

        foreach ($people as $row) {
            if ($row['id'] === $self) {
                $ownTeam = $row['teams'][$roundId] ?? null;
            }
        }

        $wall = [];

        foreach ($people as $row) {
            if (
                !in_array($roundId, $row['rounds'], true)
                || $row['id'] === $self
                || isset($finished[$row['id']])
                || isset($hidden[$row['id']])
                || $this->advanceCamera->isLeftOutOf($round, $row)
                || ($ownTeam !== null && ($row['teams'][$roundId] ?? null) === $ownTeam)
            ) {
                continue;
            }

            $wall[] = ['kind' => 'participant', 'id' => $row['id']];
        }

        return $wall;
    }
}
