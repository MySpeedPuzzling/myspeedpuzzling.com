<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Lounge;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Query\GetOnlinePeople;
use SpeedPuzzling\Web\Query\OnlineCallsAnswers;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCamera;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\OnlineCallsWhilePuzzling;
use SpeedPuzzling\Web\Value\RoundClock;

/**
 * The lounge's "Puzzle wall" (docs/features/online-competitions/venue-parts.md §4 "The puzzler's lounge", "As built:
 * F2"): those still solving, as one viewer may watch them - **the rule of the round's own strip**, nothing more: only the
 * viewer's own round (the round of their personal link), only while its clock runs, only with live video and "Participants
 * see each other" on (the get-ready page told them others may watch), only
 * entrants without a standing finish on the live board (OnlineBoard). The viewer solved the same puzzle, so no secret
 * leaks; someone of another round never sees this round's puzzle cameras here. A block works both ways: whom the viewer
 * blocked and whoever blocked the viewer are left out, with the rest of their pair or team
 * (OnlinePeople::hiddenParticipants()), and so is the viewer's own line-up. Whose camera
 * stays off for a round solved in advance is listed like everybody whose camera is off: `people` gives no video id for them
 * (OnlinePeople, AdvanceCamera), so the page draws neither - and one missing from the list would say why.
 *
 * A round without the box picture has no wall at all (LoungeDay::$withoutBoxPicture): a table shows the picture nobody has, and
 * whoever solved the puzzle may take the Done back (LoungeAccess::roundsKeepingCameras()). The Broadcast's wall is the hosts' own
 * choice of what they stream - forHosts() and forProgram() do not ask.
 *
 * A round that shows cameras while people puzzle (`callsWhilePuzzling`): only who agreed to that is on any of its walls, the
 * hosts' preview and the Broadcast too (isForTheHostsOnly()).
 *
 * The stage's Live scene shows the same wall (venue-parts.md §3 "As built: Live"): forViewer() for a phone, forHosts()
 * for the hosts' preview, forProgram() for the Broadcast's program page (stricter: only whose camera may be broadcast).
 *
 * Typed source references, like every "who is shown" list (venue-parts.md §3 "Keep the door open").
 */
final readonly class LoungeWall
{
    public function __construct(
        private OnlineBoard $onlineBoard,
        private OnlinePeopleDirectory $onlinePeopleDirectory,
        private AdvanceCamera $advanceCamera,
        private GetOnlinePeople $getOnlinePeople,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param list<string> $blocked player ids the viewer blocked
     * @param null|\Closure(): list<string> $blockersOf who blocked the viewer, when the caller asks it for another part of
     *   the same answer too (the lounge's cameras) - asked once for both
     * @return list<array{kind: string, id: string}>
     */
    public function forViewer(OnlineAccessContext $access, LoungeDay $day, array $blocked, null|\Closure $blockersOf = null): array
    {
        $round = $access->round;

        if (self::waitsForTheEnd($day, $round)) {
            return [];
        }

        $finished = $this->finishedOf($round, $access->onlineRound);

        if ($round === null || $finished === null) {
            return [];
        }

        $roundId = strtolower($round->id->toString());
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
                || ($ownTeam !== null && ($row['teams'][$roundId] ?? null) === $ownTeam)
                || self::isForTheHostsOnly($row, $access->onlineRound)
            ) {
                continue;
            }

            $wall[] = ['kind' => 'participant', 'id' => $row['id']];
        }

        if ($wall === [] || $viewer === null) {
            return $wall;
        }

        // A block works both ways here, like a lounge camera (LoungeVenue::forViewer()): whoever blocked the viewer is not
        // shown to them either, with the rest of their pair or team - one statement, only when somebody is on the wall
        $blockers = $blockersOf !== null ? $blockersOf() : $this->getOnlinePeople->blockersOf(strtolower($viewer));

        if ($blockers === []) {
            return $wall;
        }

        $blockedBy = OnlinePeople::hiddenParticipants($people, $round, strtolower($viewer), $blockers);

        return array_values(array_filter($wall, static fn (array $ref): bool => !isset($blockedBy[$ref['id']])));
    }

    /**
     * The same wall in the hosts' preview of the stage's Live scene (StageHostView): the round's own rule - its clock runs,
     * live video and "Participants see each other" on, nobody with a standing finish - without a viewer's filter (a host
     * sees every camera in the control room anyway), so the preview shows what a finisher's phone shows. The hosts'
     * `people` answer gives everybody's video id, so whose camera stays off for a round solved in advance (AdvanceCamera:
     * "whoever looks") is left out here - the stage shows to everybody, and they are not solving it now
     *
     * @return list<array{kind: string, id: string}>
     */
    public function forHosts(CompetitionRound $round, null|OnlineRound $settings): array
    {
        $finished = $this->finishedOf($round, $settings);

        if ($finished === null) {
            return [];
        }

        $roundId = strtolower($round->id->toString());
        $wall = [];

        foreach ($this->onlinePeopleDirectory->of($round->competition->id->toString())['people'] as $row) {
            if (in_array($roundId, $row['rounds'], true) && !isset($finished[$row['id']]) && $this->advanceCamera->staysOffFor($row) === null && !self::isForTheHostsOnly($row, $settings)) {
                $wall[] = ['kind' => 'participant', 'id' => $row['id']];
            }
        }

        return $wall;
    }

    /**
     * How many the program could show: of those whose camera may be broadcast, without those nobody but the hosts sees while
     * they puzzle
     *
     * @param array<string, true> $mayBeShown GetBroadcastWallConsents
     * @return array<string, true>
     */
    public function withoutThoseForTheHostsOnly(array $mayBeShown, CompetitionRound $round, null|OnlineRound $settings): array
    {
        if ($mayBeShown === [] || $settings === null || $settings->callsWhilePuzzling === OnlineCallsWhilePuzzling::Nobody) {
            return $mayBeShown;
        }

        foreach ($this->onlinePeopleDirectory->of($round->competition->id->toString())['people'] as $row) {
            if (self::isForTheHostsOnly($row, $settings)) {
                unset($mayBeShown[$row['id']]);
            }
        }

        return $mayBeShown;
    }

    /**
     * The hosts' preview of the Stage: what a finisher's phone shows, so nothing of a round without the box picture
     *
     * @return list<array{kind: string, id: string}>
     */
    public function forStagePreview(LoungeDay $day, CompetitionRound $round, null|OnlineRound $settings): array
    {
        return self::waitsForTheEnd($day, $round) ? [] : $this->forHosts($round, $settings);
    }

    /**
     * In a round that shows cameras while people puzzle everybody is asked, and a no - or no answer - was promised: only the
     * hosts see this camera while you puzzle. The wall shows those who puzzle, so they are not on it, nor on the Broadcast's
     *
     * @param array{calls: array<array-key, string>, ...} $person
     */
    private static function isForTheHostsOnly(array $person, null|OnlineRound $settings): bool
    {
        return $settings !== null
            && $settings->callsWhilePuzzling !== OnlineCallsWhilePuzzling::Nobody
            && !OnlineCallsAnswers::isShown($person, $settings->round->id->toString());
    }

    /**
     * There is a wall only while the round is not over (finishedOf()) - so without the box picture there is none
     */
    private static function waitsForTheEnd(LoungeDay $day, null|CompetitionRound $round): bool
    {
        return $round !== null && in_array(strtolower($round->id->toString()), $day->withoutBoxPicture, true);
    }

    /**
     * Who has a standing finish on the round's live board - null: no wall at all (the round does not run, no live video,
     * "Participants see each other" off)
     *
     * @return null|array<string, true>
     */
    private function finishedOf(null|CompetitionRound $round, null|OnlineRound $settings): null|array
    {
        if ($round === null || $settings === null || $settings->videoEnabled === false || $settings->participantsSeeEachOther === false) {
            return null;
        }

        // Running, or in its extra time after the limit (extra-time.md): who keeps going is still on the wall
        $clock = RoundClock::ofOnlineRound($settings, $this->clock->now());

        if ($clock->status !== RoundClock::RUNNING && $clock->isInExtraTime() === false) {
            return null;
        }

        $finished = [];

        foreach ($this->onlineBoard->of(strtolower($round->id->toString()))['rows'] ?? [] as $row) {
            foreach ($row['ids'] as $id) {
                $finished[$id] = true;
            }
        }

        return $finished;
    }

    /**
     * The Broadcast's program page (venue-parts.md §3 "As built: B", design stage-and-broadcast.md §4.2, §7): the hosts'
     * wall (forHosts(): the round's own rule, AdvanceCamera keeps a camera off) and of it only whose camera may be
     * broadcast - `$mayBeShown` from GetBroadcastWallConsents (the round's consent given with the broadcast line after the
     * switch, no withdrawn media consent, no ban or take-out). The program has no viewer, so no block hides anybody here,
     * as on the public results; a private player's camera may show, their name never (OnlinePeople::forProgram())
     *
     * @param array<string, true> $mayBeShown participant id (lower case) => may be shown
     * @return list<array{kind: string, id: string}>
     */
    public function forProgram(CompetitionRound $round, null|OnlineRound $settings, array $mayBeShown): array
    {
        if ($mayBeShown === []) {
            return [];
        }

        return array_values(array_filter(
            $this->forHosts($round, $settings),
            static fn (array $ref): bool => isset($mayBeShown[strtolower($ref['id'])]),
        ));
    }
}
